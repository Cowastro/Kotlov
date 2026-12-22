<?php

namespace App\Filament\Resources\CommercialDocuments;

use App\Filament\Resources\CommercialDocuments\Actions\RecordCommercialDocumentContactAction;
use App\Filament\Resources\CommercialDocuments\Pages\CreateCommercialDocument;
use App\Filament\Resources\CommercialDocuments\Pages\EditCommercialDocument;
use App\Filament\Resources\CommercialDocuments\Pages\ListCommercialDocuments;
use App\Filament\Resources\CommercialDocuments\Pages\ViewCommercialDocument;
use App\Filament\Resources\CrmMailThreads\CrmMailThreadResource;
use App\Filament\Resources\MarketResearchReports\MarketResearchReportResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\Category;
use App\Models\CommercialDocument;
use App\Models\CommercialDocumentPortalLink;
use App\Models\CrmContact;
use App\Models\CrmCounterparty;
use App\Models\Product;
use App\Services\CommercialDocuments\CommercialDocumentPortal;
use App\Services\CommercialDocuments\CommercialDocumentReadiness;
use App\Services\CommercialDocuments\CommercialDocumentRevisionComparison;
use App\Services\CommercialDocuments\CommercialDocumentSentMail;
use App\Services\CommercialDocuments\CommercialOfferCopilotService;
use App\Services\CommercialDocuments\InvoiceAccounting;
use App\Services\CommercialDocuments\InvoiceMargin;
use App\Services\CommercialDocuments\QuickCommercialOfferService;
use App\Services\Crm\BelarusTaxpayerRegistry;
use App\Services\Crm\CrmCounterpartyFromTaxpayerLookup;
use App\Services\Market\MarketWebResearchService;
use App\Services\Suppliers\SupplierOfferCards;
use App\Services\Suppliers\WebProductSources;
use App\Services\Telephony\PhoneNumber;
use App\Support\AdminPhoneLinks;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class CommercialDocumentResource extends Resource
{
    protected static ?string $model = CommercialDocument::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentCurrencyDollar;

    protected static ?string $navigationLabel = 'КП и счета';

    protected static ?string $modelLabel = 'документ';

    protected static ?string $pluralModelLabel = 'Коммерческие предложения и счета';

    protected static ?string $recordTitleAttribute = 'number';

    protected static ?int $navigationSort = 2;

    public static function getNavigationGroup(): ?string
    {
        return 'Продажи';
    }

    private static function displayStatus(CommercialDocument $record): string
    {
        $label = $record->statusLabel();

        return $record->type === 'invoice' && $record->status === 'paid' && $label === CommercialDocument::STATUSES['paid']
            ? 'Оплачен вручную'
            : $label;
    }

    public static function canEdit($record): bool
    {
        // A reviewed accounting calculation does not lock the draft: saving the edit form resets it
        // (EditCommercialDocument::beforeSave). Only a 1C export freezes the invoice.
        return parent::canEdit($record) && $record->status === 'draft'
            && ! $record->onec_invoice_guid && ! app(InvoiceAccounting::class)->hasExport($record);
    }

    public static function canEditTerms(CommercialDocument $record): bool
    {
        return $record->type === 'invoice' && filled($record->onec_invoice_guid)
            && in_array($record->status, ['draft', 'sent'], true)
            && parent::canEdit($record);
    }

    private static function termsAction(): Action
    {
        return Action::make('invoice_terms')->label('Изменить условия')->icon('heroicon-o-pencil-square')
            ->visible(fn (CommercialDocument $record): bool => self::canEditTerms($record))
            ->modalHeading(fn (CommercialDocument $record): string => 'Условия счёта '.$record->number)
            ->modalDescription('Изменения попадут в CRM и новый PDF. Заказ в 1С, товары и суммы сохранятся. Клиенту ничего не отправится.')
            ->modalSubmitActionLabel('Сохранить условия')
            ->fillForm(fn (CommercialDocument $record): array => $record->only(['delivery_to_client', 'payment_terms', 'delivery_terms', 'notes']))
            ->schema([
                Toggle::make('delivery_to_client')->label('Доставка до клиента'),
                Select::make('payment_preset')->label('Типовая оплата')->options(self::paymentTermsPresets())
                    ->live()->dehydrated(false)->afterStateUpdated(fn ($state, Set $set) => filled($state) ? $set('payment_terms', $state) : null),
                Textarea::make('payment_terms')->label('Условия оплаты')->rows(2)->required()->maxLength(255),
                Textarea::make('delivery_terms')->label('Срок и условия поставки')->rows(2)->required()->maxLength(255),
                Textarea::make('notes')->label('Примечание для клиента')->rows(3)->maxLength(10000),
            ])
            ->action(function (CommercialDocument $record, array $data): void {
                DB::transaction(function () use ($record, $data) {
                    $invoice = CommercialDocument::lockForUpdate()->findOrFail($record->id);
                    abort_unless(self::canEditTerms($invoice), 403);
                    $invoice->fill(collect($data)->only(['delivery_to_client', 'payment_terms', 'delivery_terms', 'notes'])->all());
                    $invoice->saveQuietly();
                });
                $record->refresh();
                Notification::make()->success()->title('Условия счёта сохранены')->send();
            });
    }

    public static function canDelete($record): bool
    {
        return parent::canDelete($record)
            && $record->status === 'draft'
            && ! $record->onec_invoice_guid && ! app(InvoiceAccounting::class)->hasExport($record)
            && (! $record->exists || ! $record->order()->exists());
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['manager', 'items', 'mailThread', 'clientCounterparty', 'clientContact', 'order']);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            Section::make('Документ')
                ->icon('heroicon-o-document-text')
                ->columns(4)
                ->columnSpanFull()
                ->schema([
                    Hidden::make('crm_mail_thread_id'),
                    Hidden::make('source_order_id'),
                    Select::make('type')->label('Тип')->options(CommercialDocument::TYPES)->default('quote')->required()->native(false)->live()
                        ->disabled(fn ($livewire): bool => $livewire instanceof CreateCommercialDocument && (bool) $livewire->mailHandoffThreadId),
                    Select::make('status')->label('Статус')->options(CommercialDocument::STATUSES)->default('draft')->required()->native(false),
                    DatePicker::make('issued_at')->label('Дата')->default(today())->required()->native(false),
                    DatePicker::make('valid_until')->label('Действует до')->default(today()->addDays(10))->native(false),
                    Select::make('manager_id')->label('Менеджер')->relationship('manager', 'name')->default(fn () => auth()->id())->searchable()->preload(),
                    Placeholder::make('revision_label')
                        ->label('Редакция')
                        ->content(fn (?CommercialDocument $record): string => '№ '.($record?->revision_number ?: 1)),
                ]),

            Section::make('Клиент')
                ->icon('heroicon-o-user')
                ->columns(2)
                ->columnSpanFull()
                ->schema([
                    Select::make('crm_counterparty_id')
                        ->label('Контрагент CRM')
                        ->placeholder('Начните вводить компанию, УНП, email или телефон')
                        ->helperText('Если контрагент не найден, он будет создан автоматически при сохранении документа.')
                        ->searchable()
                        ->live()
                        ->getSearchResultsUsing(fn (string $search): array => self::searchCounterparties($search))
                        ->getOptionLabelUsing(fn (mixed $value): ?string => self::counterpartyOptionLabel($value))
                        ->afterStateUpdated(fn (mixed $state, Set $set) => self::fillClientFromCounterparty($state, $set))
                        ->columnSpanFull(),
                    Hidden::make('client_default_discount_percent')->default(0)->dehydrated(false),
                    Select::make('crm_contact_id')
                        ->label('Контактное лицо CRM')
                        ->placeholder('Выберите получателя коммерческого предложения')
                        ->options(fn (Get $get): array => self::contactOptions($get('crm_counterparty_id')))
                        ->getOptionLabelUsing(fn (mixed $value, Get $get): ?string => self::contactOptionLabel($value, $get('crm_counterparty_id')))
                        ->searchable()
                        ->live()
                        ->afterStateUpdated(fn (mixed $state, Get $get, Set $set) => self::fillClientFromContact($state, $set, $get('crm_counterparty_id'))),
                    TextInput::make('client_company')->label('Компания')->maxLength(255),
                    TextInput::make('client_legal_name')->label('Юридическое название')->maxLength(255)->columnSpanFull(),
                    TextInput::make('client_name')->label('Контактное лицо')->maxLength(255),
                    TextInput::make('client_email')->label('Email')->email()->maxLength(255),
                    TextInput::make('client_phone')->label('Телефон')->tel()->maxLength(64),
                    TextInput::make('client_unp')->label('УНП / ИНН')->maxLength(32)
                        ->helperText('Сохраняется у контрагента и подставляется в следующие КП. Пустое поле не удаляет УНП из справочника.')
                        ->afterStateHydrated(function (TextInput $component, Get $get, mixed $state): void {
                            if (blank($state) && $get('crm_counterparty_id')) {
                                $component->state(CrmCounterparty::query()->whereKey($get('crm_counterparty_id'))->value('unp'));
                            }
                        }),
                    Textarea::make('client_address')->label('Юридический адрес')->rows(2),
                    SchemaActions::make([
                        Action::make('lookup_client_requisites')
                            ->label('Подобрать реквизиты по УНП')
                            ->icon('heroicon-o-magnifying-glass')
                            ->color('info')
                            ->modalHeading('Проверка реквизитов покупателя')
                            ->modalDescription('Сначала используется карточка CRM / 1С, затем публичный реестр МНС. Проверьте найденные данные перед применением.')
                            ->modalSubmitActionLabel('Применить реквизиты')
                            ->fillForm(function (Get $get): array {
                                $lookup = app(BelarusTaxpayerRegistry::class)->lookup((string) $get('client_unp'));
                                if (! $lookup) {
                                    Notification::make()
                                        ->warning()
                                        ->title('Реквизиты не найдены')
                                        ->body('Проверьте УНП: для поиска белорусской организации требуется 9 цифр.')
                                        ->send();
                                }

                                return [
                                    'lookup_source' => $lookup['source'] ?? 'Не найдено',
                                    'lookup_status' => $lookup['status'] ?? null,
                                    'found_counterparty_id' => $lookup['crm_counterparty_id'] ?? null,
                                    'found_unp' => $lookup['unp'] ?? $get('client_unp'),
                                    'found_legal_name' => $lookup['legal_name'] ?? $get('client_legal_name'),
                                    'found_company' => $lookup['short_name'] ?? $get('client_company'),
                                    'found_address' => $lookup['address'] ?? $get('client_address'),
                                    'found_email' => $lookup['email'] ?? $get('client_email'),
                                    'found_phone' => $lookup['phone'] ?? $get('client_phone'),
                                    'found_registered_at' => $lookup['registered_at'] ?? null,
                                ];
                            })
                            ->schema([
                                TextInput::make('lookup_source')->label('Источник')->readOnly(),
                                TextInput::make('lookup_status')->label('Статус в источнике')->readOnly(),
                                Hidden::make('found_counterparty_id'),
                                TextInput::make('found_unp')->label('УНП')->required(),
                                TextInput::make('found_company')->label('Краткое название')->required(),
                                TextInput::make('found_legal_name')->label('Юридическое название')->required()->columnSpanFull(),
                                Textarea::make('found_address')->label('Юридический адрес')->rows(2)->columnSpanFull(),
                                TextInput::make('found_email')->label('Email')->email(),
                                TextInput::make('found_phone')->label('Телефон'),
                                Hidden::make('found_registered_at'),
                            ])
                            ->action(function (array $data, Get $get, Set $set): void {
                                $saved = app(CrmCounterpartyFromTaxpayerLookup::class)->upsert([
                                    'unp' => $data['found_unp'],
                                    'short_name' => $data['found_company'],
                                    'legal_name' => $data['found_legal_name'],
                                    'address' => $data['found_address'] ?? null,
                                    'email' => $data['found_email'] ?? null,
                                    'phone' => $data['found_phone'] ?? null,
                                    'registered_at' => $data['found_registered_at'] ?? null,
                                ], auth()->id(), (string) $get('client_name'));

                                $set('crm_contact_id', null);
                                $set('crm_counterparty_id', $saved['counterparty']->id);
                                $set('crm_contact_id', $saved['contact']?->id);
                                $set('client_unp', $data['found_unp']);
                                $set('client_company', $data['found_company']);
                                $set('client_legal_name', $data['found_legal_name']);
                                $set('client_address', $data['found_address'] ?? null);
                                $set('client_email', $data['found_email'] ?? null);
                                $set('client_phone', $data['found_phone'] ?? null);

                                Notification::make()
                                    ->success()
                                    ->title($saved['created'] ? 'Контрагент создан в CRM' : 'Контрагент обновлён в CRM')
                                    ->body('Реквизиты применены и будут доступны в следующих КП.')
                                    ->send();
                            }),
                    ])->columnSpanFull(),
                ]),

            Section::make('Подбор товаров из базы')
                ->visible(fn (Get $get): bool => ($get('currency') ?: 'BYN') === 'BYN')
                ->description('Введите название, артикул, бренд или поставщика. Отметьте нужные товары и добавьте их в КП.')
                ->icon('heroicon-o-magnifying-glass')
                ->columnSpanFull()
                ->schema([
                    TextInput::make('catalog_search')
                        ->label('Поиск по базе товаров')
                        ->placeholder('Например: Tatra KT95-N, Grundfos, PS-008.538 или название поставщика')
                        ->dehydrated(false)
                        ->columnSpanFull(),
                    Hidden::make('catalog_result_labels')->default([])->dehydrated(false),
                    Select::make('catalog_product_ids')
                        ->label('Найденные товары')
                        ->helperText('Отметьте один или несколько товаров. Без вашего выбора ничего в КП не добавится.')
                        ->multiple()
                        ->searchable()
                        ->dehydrated(false)
                        ->options(fn (Get $get): array => (array) $get('catalog_result_labels'))
                        ->getSearchResultsUsing(fn (string $search): array => app(QuickCommercialOfferService::class)->catalogSearchProducts($search))
                        ->getOptionLabelsUsing(fn (array $values): array => app(QuickCommercialOfferService::class)->productLabels($values))
                        ->columnSpanFull(),
                    SchemaActions::make([
                        Action::make('search_catalog')
                            ->label('Найти в базе')
                            ->icon('heroicon-o-magnifying-glass')
                            ->color('warning')
                            ->action(function (Get $get, Set $set): void {
                                $search = trim((string) $get('catalog_search'));
                                if ($search === '') {
                                    Notification::make()->warning()->title('Введите название, артикул или бренд')->send();

                                    return;
                                }

                                $results = app(QuickCommercialOfferService::class)->catalogSearchProducts($search);
                                $set('catalog_result_labels', $results);
                                $set('catalog_product_ids', []);

                                Notification::make()
                                    ->title($results === [] ? 'В базе ничего не найдено' : 'Товары найдены')
                                    ->body($results === []
                                        ? 'Попробуйте артикул, бренд или более короткое название.'
                                        : 'Найдено: '.count($results).'. Отметьте нужные позиции.')
                                    ->color($results === [] ? 'warning' : 'success')
                                    ->send();
                            }),
                        Action::make('add_catalog_products')
                            ->label('Добавить выбранные в КП')
                            ->icon('heroicon-o-plus-circle')
                            ->color('success')
                            ->action(function (Get $get, Set $set): void {
                                $selected = array_values(array_unique(array_map('intval', (array) $get('catalog_product_ids'))));
                                if ($selected === []) {
                                    Notification::make()->warning()->title('Выберите хотя бы один товар')->send();

                                    return;
                                }

                                $items = (array) $get('items');
                                $existingIds = collect($items)->pluck('product_id')->filter()->map(fn ($id): int => (int) $id)->all();
                                $newIds = array_values(array_diff($selected, $existingIds));
                                $rows = app(CommercialOfferCopilotService::class)->itemRows($newIds);
                                $defaultDiscount = min(100, max(0, (float) $get('client_default_discount_percent')));
                                foreach ($rows as $row) {
                                    $row['discount_percent'] = $defaultDiscount;
                                    $row['line_total'] = round(
                                        (float) $row['unit_price'] * (float) $row['quantity'] * (1 - ($defaultDiscount / 100)),
                                        2,
                                    );
                                    $items[(string) Str::uuid()] = $row;
                                }
                                $set('items', $items);

                                Notification::make()
                                    ->success()
                                    ->title($rows === [] ? 'Все выбранные товары уже добавлены' : 'Товары добавлены в КП')
                                    ->body($rows === [] ? null : 'Добавлено позиций: '.count($rows).'. Цены можно проверить по рынку ниже.')
                                    ->send();
                            }),
                    ])->key('catalog_actions')->columnSpanFull(),
                    // Not in the catalogue: a supplier price row becomes a hidden card and a КП line.
                    Hidden::make('supplier_offer_labels')->default([])->dehydrated(false),
                    Select::make('supplier_offer_id')
                        ->label('Нет в каталоге — найдено в прайсах поставщиков')
                        ->helperText('Выберите позицию: создадим карточку с фото и характеристиками поставщика и добавим её в КП. На сайте карточка появится после проверки.')
                        ->options(fn (Get $get): array => (array) $get('supplier_offer_labels'))
                        ->dehydrated(false)
                        ->live()
                        ->afterStateUpdated(fn ($state, Set $set) => $set('supplier_offer_category_id', $state ? app(SupplierOfferCards::class)->suggestedCategoryId((int) $state) : null))
                        ->visible(fn (Get $get): bool => (array) $get('supplier_offer_labels') !== [])
                        ->columnSpanFull(),
                    Select::make('supplier_offer_category_id')
                        ->label('Категория новой карточки')
                        ->options(fn (): array => Category::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable()
                        ->dehydrated(false)
                        ->visible(fn (Get $get): bool => filled($get('supplier_offer_id'))),
                    TextInput::make('supplier_offer_source_url')
                        ->label('Страница с фото и характеристиками')
                        ->helperText('Необязательно: для ТСК страницу aqualider.by найдём сами.')
                        ->url()
                        ->dehydrated(false)
                        ->visible(fn (Get $get): bool => filled($get('supplier_offer_id'))),
                    SchemaActions::make([
                        Action::make('search_supplier_offers')
                            ->label('Найти у поставщиков')
                            ->icon('heroicon-o-truck')
                            ->color('gray')
                            ->action(function (Get $get, Set $set): void {
                                $search = trim((string) $get('catalog_search'));
                                if ($search === '') {
                                    Notification::make()->warning()->title('Введите название или артикул в поиск выше')->send();

                                    return;
                                }
                                $results = app(SupplierOfferCards::class)->search($search);
                                $set('supplier_offer_labels', $results);
                                $set('supplier_offer_id', null);
                                Notification::make()
                                    ->title($results === [] ? 'В прайсах поставщиков не найдено' : 'Найдено в прайсах: '.count($results))
                                    ->body($results === [] ? 'Попробуйте модель без лишних слов, например «WRS D 50-120».' : 'Выберите позицию и нажмите «Создать карточку и добавить в КП».')
                                    ->color($results === [] ? 'warning' : 'success')
                                    ->send();
                            }),
                        Action::make('create_from_supplier_offer')
                            ->label('Создать карточку и добавить в КП')
                            ->icon('heroicon-o-sparkles')
                            ->color('primary')
                            ->visible(fn (Get $get): bool => filled($get('supplier_offer_id')))
                            ->action(function (Get $get, Set $set): void {
                                try {
                                    $product = app(SupplierOfferCards::class)->create(
                                        (int) $get('supplier_offer_id'),
                                        (int) $get('supplier_offer_category_id') ?: null,
                                        trim((string) $get('supplier_offer_source_url')) ?: null,
                                        auth()->id(),
                                    );
                                } catch (\RuntimeException $e) {
                                    Notification::make()->warning()->title($e->getMessage())->send();

                                    return;
                                }
                                $items = (array) $get('items');
                                $defaultDiscount = min(100, max(0, (float) $get('client_default_discount_percent')));
                                foreach (app(CommercialOfferCopilotService::class)->itemRows([$product->id]) as $row) {
                                    $row['discount_percent'] = $defaultDiscount;
                                    $row['line_total'] = round((float) $row['unit_price'] * (float) $row['quantity'] * (1 - ($defaultDiscount / 100)), 2);
                                    $items[(string) Str::uuid()] = $row;
                                }
                                $set('items', $items);
                                $set('supplier_offer_id', null);
                                $set('supplier_offer_labels', []);
                                Notification::make()
                                    ->success()
                                    ->title('Карточка создана и добавлена в КП')
                                    ->body($product->name.'. На сайте она скрыта до проверки; описание допишется автоматически в течение 15 минут.'
                                        .((float) $product->price > 0 ? '' : ' У поставщика нет РРЦ — укажите цену в строке КП.'))
                                    ->send();
                            }),
                    ])->key('supplier_offer_actions')->columnSpanFull(),
                    // Not in any supplier price either: a product page from the internet becomes the card.
                    Hidden::make('web_source_labels')->default([])->dehydrated(false),
                    Select::make('web_source_url')
                        ->label('Страницы товара в интернете')
                        ->helperText('Выберите страницу производителя или магазина с фото и характеристиками именно этой модели.')
                        ->options(fn (Get $get): array => (array) $get('web_source_labels'))
                        ->dehydrated(false)
                        ->live()
                        ->visible(fn (Get $get): bool => (array) $get('web_source_labels') !== [])
                        ->columnSpanFull(),
                    TextInput::make('web_card_name')
                        ->label('Название новой карточки')
                        ->dehydrated(false)
                        ->visible(fn (Get $get): bool => filled($get('web_source_url'))),
                    TextInput::make('web_card_brand')
                        ->label('Бренд')
                        ->dehydrated(false)
                        ->visible(fn (Get $get): bool => filled($get('web_source_url'))),
                    Select::make('web_card_category_id')
                        ->label('Категория новой карточки')
                        ->options(fn (): array => Category::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable()
                        ->dehydrated(false)
                        ->visible(fn (Get $get): bool => filled($get('web_source_url'))),
                    TextInput::make('web_card_price')
                        ->label('Цена для клиента, BYN')
                        ->helperText('Необязательно: можно указать позже в строке КП.')
                        ->numeric()
                        ->minValue(0)
                        ->dehydrated(false)
                        ->visible(fn (Get $get): bool => filled($get('web_source_url'))),
                    SchemaActions::make([
                        Action::make('search_web_sources')
                            ->label('Найти в интернете')
                            ->icon('heroicon-o-globe-alt')
                            ->color('gray')
                            ->action(function (Get $get, Set $set): void {
                                $search = trim((string) $get('catalog_search'));
                                $sources = app(WebProductSources::class);
                                if (! $sources->isConfigured()) {
                                    Notification::make()->warning()->title('Поиск в интернете не настроен')->body('Нужен ключ SERPER_API_KEY на сервере.')->send();

                                    return;
                                }
                                if (mb_strlen($search) < 3) {
                                    Notification::make()->warning()->title('Введите модель в поиск выше')->send();

                                    return;
                                }
                                $results = $sources->search($search);
                                $set('web_source_labels', $results);
                                $set('web_source_url', null);
                                $set('web_card_name', $search);
                                Notification::make()
                                    ->title($results === [] ? 'Подходящих страниц не найдено' : 'Найдено страниц: '.count($results))
                                    ->body($results === [] ? 'Уточните модель или бренд.' : 'Выберите страницу именно этой модели, укажите категорию и создайте карточку.')
                                    ->color($results === [] ? 'warning' : 'success')
                                    ->send();
                            }),
                        Action::make('create_from_web')
                            ->label('Создать карточку из страницы и добавить в КП')
                            ->icon('heroicon-o-sparkles')
                            ->color('primary')
                            ->visible(fn (Get $get): bool => filled($get('web_source_url')))
                            ->action(function (Get $get, Set $set): void {
                                try {
                                    $product = app(SupplierOfferCards::class)->createFromWeb(
                                        (string) $get('web_card_name'),
                                        trim((string) $get('web_card_brand')) ?: null,
                                        (int) $get('web_card_category_id'),
                                        (string) $get('web_source_url'),
                                        filled($get('web_card_price')) ? (float) $get('web_card_price') : null,
                                        auth()->id(),
                                    );
                                } catch (\RuntimeException $e) {
                                    Notification::make()->warning()->title($e->getMessage())->send();

                                    return;
                                }
                                $items = (array) $get('items');
                                $defaultDiscount = min(100, max(0, (float) $get('client_default_discount_percent')));
                                foreach (app(CommercialOfferCopilotService::class)->itemRows([$product->id]) as $row) {
                                    $row['discount_percent'] = $defaultDiscount;
                                    $row['line_total'] = round((float) $row['unit_price'] * (float) $row['quantity'] * (1 - ($defaultDiscount / 100)), 2);
                                    $items[(string) Str::uuid()] = $row;
                                }
                                $set('items', $items);
                                foreach (['web_source_url', 'web_card_brand', 'web_card_price'] as $field) {
                                    $set($field, null);
                                }
                                $set('web_source_labels', []);
                                Notification::make()
                                    ->success()
                                    ->title('Карточка создана из страницы и добавлена в КП')
                                    ->body($product->name.'. Поставщика у неё пока нет — закупку уточните отдельно. На сайте карточка скрыта до проверки.'
                                        .((float) $product->price > 0 ? '' : ' Укажите цену в строке КП.'))
                                    ->send();
                            }),
                    ])->key('web_source_actions')->columnSpanFull(),
                ]),

            Section::make('Товары и услуги')
                ->description('Найдите товар по названию или артикулу. Название и цена сохраняются в документе как снимок и потом не меняются вместе с каталогом.')
                ->icon('heroicon-o-shopping-cart')
                ->columnSpanFull()
                ->schema([
                    Repeater::make('items')
                        ->relationship()
                        ->label('Позиции')
                        ->addActionLabel('Добавить позицию')
                        ->reorderable()
                        ->orderColumn('sort_order')
                        ->defaultItems(1)
                        ->columns(12)
                        ->schema([
                            Select::make('product_id')
                                ->label('Товар сайта')
                                ->placeholder('Найти на сайте или оставить пустым')
                                ->helperText('Товара нет на сайте? Оставьте поле пустым и впишите наименование, единицу и цену вручную.')
                                ->relationship('product', 'name', modifyQueryUsing: fn (Builder $query): Builder => $query->orderBy('name'))
                                ->getOptionLabelFromRecordUsing(fn (Product $record): string => trim($record->name.' · '.($record->sku ?: 'без артикула')))
                                ->searchable(['name', 'sku'])
                                ->live()
                                ->afterStateUpdated(function ($state, callable $set, callable $get, $livewire): void {
                                    $product = $state ? Product::query()->find($state) : null;
                                    if (! $product) {
                                        return;
                                    }
                                    $discount = min(100, max(0, (float) $get('discount_percent')));
                                    $set('name', $product->name);
                                    $set('sku', $product->sku);
                                    $set('unit', $product->unit ?: 'шт.');
                                    if ($livewire instanceof CreateCommercialDocument && $livewire->mailHandoffThreadId) {
                                        return; // Linking a catalog identity preserves the reviewed mail price.
                                    }
                                    if (($get('../../currency') ?: 'BYN') !== 'BYN') {
                                        $set('unit_price', null);
                                        $set('line_total', null);

                                        return; // A catalog BYN price cannot become an unconverted foreign amount.
                                    }
                                    $set('unit_price', (float) $product->price);
                                    $set('line_total', round((float) $product->price * (1 - ($discount / 100)), 2));
                                })
                                ->columnSpan(4),
                            TextInput::make('name')->label('Наименование')->required()->maxLength(255)->columnSpan(4),
                            TextInput::make('sku')->label('Артикул')->maxLength(100)->columnSpan(2),
                            TextInput::make('unit')->label('Ед.')->default('шт.')->required()->columnSpan(2),
                            TextInput::make('quantity')->label('Кол-во')->numeric()->minValue(0.001)->default(1)->required()->live(onBlur: true)
                                ->afterStateUpdated(fn ($state, callable $get, callable $set) => self::updateLineTotal($get, $set))->columnSpan(2),
                            TextInput::make('unit_price')->label('Цена за единицу')->numeric()->minValue(0)->default(0)->required()->live(onBlur: true)
                                ->afterStateUpdated(fn ($state, callable $get, callable $set) => self::updateLineTotal($get, $set))->columnSpan(3),
                            TextInput::make('discount_percent')->label('Скидка, %')->numeric()->minValue(0)->maxValue(100)
                                ->default(fn (Get $get): float => (float) ($get('../../client_default_discount_percent') ?: 0))->live(onBlur: true)
                                ->afterStateUpdated(fn ($state, callable $get, callable $set) => self::updateLineTotal($get, $set))->columnSpan(2),
                            TextInput::make('vat_rate')->label('НДС, %')->numeric()->minValue(0)->default(20)->required()->columnSpan(2),
                            TextInput::make('line_total')->label('Сумма строки')->numeric()->readOnly()->dehydrated()->default(0)->columnSpan(3),
                            Placeholder::make('pricing_insight')
                                ->label('Цена, рынок и маржа')
                                ->content(function (Get $get): HtmlString {
                                    $productId = (int) $get('product_id');
                                    if ($productId <= 0) {
                                        return new HtmlString(filled($get('name'))
                                            ? '<span class="text-sm text-warning-600">Позиция вне каталога: закупку и маржу проверьте вручную.</span>'
                                            : '<span class="text-sm text-gray-500">Выберите товар, чтобы увидеть закупочную цену, маржу и рынок, или впишите позицию вне каталога вручную.</span>');
                                    }

                                    $pricing = app(CommercialOfferCopilotService::class)->pricing($productId, (float) $get('unit_price'));

                                    return self::pricingInsightHtml($pricing);
                                })
                                ->columnSpan(9),
                            SchemaActions::make([
                                Action::make('compare_market')
                                    ->label('Рынок / исследование')
                                    ->icon('heroicon-o-globe-alt')
                                    ->color('info')
                                    ->slideOver()
                                    ->modalWidth('7xl')
                                    ->modalHeading(fn (Get $get): string => 'Исследование рынка · '.(Product::query()->find((int) $get('product_id'))?->name ?: 'товар не выбран'))
                                    ->modalDescription('ИИ выполнит живой поиск в интернете, проверит точность модели и покажет вывод со ссылками. Обычно это занимает до двух минут.')
                                    ->modalSubmitAction(false)
                                    ->modalCancelActionLabel('Закрыть')
                                    ->modalContent(function (Get $get) {
                                        $product = Product::query()->find((int) $get('product_id'));
                                        if (! $product) {
                                            return view('filament.market.live-price-research', [
                                                'research' => [
                                                    'status' => 'error',
                                                    'message' => 'Сначала выберите товар.',
                                                ],
                                                'pricing' => [],
                                            ]);
                                        }

                                        $quotePrice = (float) $get('unit_price');

                                        return view('filament.market.live-price-research', [
                                            'research' => app(MarketWebResearchService::class)->research($product, $quotePrice),
                                            'pricing' => app(CommercialOfferCopilotService::class)->pricing($product->id, $quotePrice),
                                        ]);
                                    }),
                                Action::make('refresh_market')
                                    ->label('Обновить')
                                    ->icon('heroicon-o-arrow-path')
                                    ->color('warning')
                                    ->requiresConfirmation()
                                    ->modalHeading('Обновить исследование рынка?')
                                    ->modalDescription('Будет выполнен новый веб-поиск. Новый результат сохранится в карточке товара и заменит сохранённый результат при следующих просмотрах.')
                                    ->visible(fn (Get $get): bool => (int) $get('product_id') > 0)
                                    ->action(function (Get $get): void {
                                        $product = Product::query()->find((int) $get('product_id'));
                                        if (! $product) {
                                            Notification::make()->danger()->title('Сначала выберите товар')->send();

                                            return;
                                        }

                                        $research = app(MarketWebResearchService::class)->research(
                                            $product,
                                            (float) $get('unit_price'),
                                            forceRefresh: true,
                                        );

                                        Notification::make()
                                            ->title(($research['status'] ?? null) === 'ready'
                                                ? 'Исследование обновлено и сохранено'
                                                : 'Не удалось обновить исследование')
                                            ->body((string) (($research['status'] ?? null) === 'ready'
                                                ? 'Следующий просмотр рынка возьмёт этот результат из карточки товара.'
                                                : ($research['message'] ?? 'Провайдер не вернул готовый отчёт.')))
                                            ->color(($research['status'] ?? null) === 'ready' ? 'success' : 'danger')
                                            ->send();
                                    }),
                                Action::make('market_research_history')
                                    ->label('История')
                                    ->icon('heroicon-o-archive-box')
                                    ->color('gray')
                                    ->visible(fn (Get $get): bool => Product::query()
                                        ->find((int) $get('product_id'))
                                        ?->marketResearchReports()
                                        ->exists() ?? false)
                                    ->url(fn (Get $get): string => MarketResearchReportResource::getUrl('index', [
                                        'filters' => ['product_id' => ['value' => (int) $get('product_id')]],
                                    ]))
                                    ->openUrlInNewTab(),
                            ])->key('pricing_actions')->columnSpan(3),
                        ]),
                ]),

            Section::make('Итоги и примечание')
                ->icon('heroicon-o-calculator')
                ->columns(3)
                ->columnSpanFull()
                ->schema([
                    TextInput::make('discount_total')->label('Дополнительная скидка')->numeric()->minValue(0)->default(0)->prefix(fn (Get $get): string => (string) $get('currency')),
                    TextInput::make('delivery_price')->label('Стоимость доставки')->numeric()->minValue(0)->default(0)->prefix(fn (Get $get): string => (string) $get('currency')),
                    Select::make('currency')->label('Валюта')->options(['BYN' => 'BYN', 'RUB' => 'RUB', 'EUR' => 'EUR', 'USD' => 'USD', 'PLN' => 'PLN'])->default('BYN')->required(),
                    Toggle::make('delivery_to_client')
                        ->label('Доставка до клиента')
                        ->helperText('В КП будет явно указано, что товар доставляется клиенту.')
                        ->default(false)
                        ->inline(false),
                    Toggle::make('allow_unconfirmed_purchase_price')
                        ->visible(fn (Get $get): bool => $get('type') !== 'quote')
                        ->label('Разрешить документ без подтверждённой входной цены')
                        ->helperText('Отправка не будет заблокирована, но в карточке КП останется заметное предупреждение.')
                        ->default(false)
                        ->inline(false)
                        ->columnSpan(2),
                    Select::make('payment_terms_preset')
                        ->label('Типовая оплата')
                        ->placeholder('Выберите готовый вариант')
                        ->options(self::paymentTermsPresets())
                        ->native(false)
                        ->live()
                        ->dehydrated(false)
                        ->afterStateUpdated(fn (mixed $state, Set $set) => filled($state) ? $set('payment_terms', $state) : null),
                    TextInput::make('payment_terms')
                        ->label('Условия оплаты')
                        ->placeholder('Например: 100% предоплата')
                        ->default('Безналичный расчёт по выставленному счёту.')
                        ->required()
                        ->maxLength(255)
                        ->columnSpan(2),
                    Select::make('delivery_terms_preset')
                        ->label('Типовая поставка')
                        ->placeholder('Выберите готовый вариант')
                        ->options(self::deliveryTermsPresets())
                        ->native(false)
                        ->live()
                        ->dehydrated(false)
                        ->afterStateUpdated(fn (mixed $state, Set $set) => filled($state) ? $set('delivery_terms', $state) : null),
                    TextInput::make('delivery_terms')
                        ->label('Срок поставки')
                        ->placeholder('Например: 3–5 рабочих дней после оплаты')
                        ->default('Срок и способ поставки согласовываются с менеджером.')
                        ->required()
                        ->maxLength(255)
                        ->columnSpan(2),
                    Textarea::make('notes')->label('Примечание для клиента')->rows(3)->columnSpanFull(),
                ]),
        ]);
    }

    /** @return array<string, string> */
    public static function paymentTermsPresets(): array
    {
        return [
            'Безналичный расчёт по выставленному счёту.' => 'Безналичный расчёт по счёту',
            '100% предоплата.' => '100% предоплата',
            '50% предоплата, 50% перед отгрузкой.' => '50% предоплата / 50% перед отгрузкой',
            'Оплата по факту поставки.' => 'Оплата по факту поставки',
            'Отсрочка платежа 5 банковских дней.' => 'Отсрочка 5 банковских дней',
        ];
    }

    /** @return array<string, string> */
    public static function deliveryTermsPresets(): array
    {
        return [
            'Срок и способ поставки согласовываются с менеджером.' => 'По согласованию с менеджером',
            '1–2 рабочих дня после оплаты.' => '1–2 рабочих дня после оплаты',
            '3–5 рабочих дней после оплаты.' => '3–5 рабочих дней после оплаты',
            '10–15 рабочих дней после оплаты.' => '10–15 рабочих дней после оплаты',
            'Доставка до склада покупателя.' => 'Доставка до склада покупателя',
            'Самовывоз со склада.' => 'Самовывоз со склада',
        ];
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(['default' => 1, 'xl' => 12])
            ->components([
                ViewEntry::make('document_chain')
                    ->hiddenLabel()
                    ->columnSpanFull()
                    ->visible(fn (CommercialDocument $record): bool => $record->type === 'invoice'
                        || ($record->type === 'quote' && $record->derivedDocuments()->where('type', 'invoice')->exists()))
                    ->view('filament.commercial-documents.document-chain', fn (CommercialDocument $record): array => [
                        'quote' => $record->type === 'quote' ? $record : $record->sourceDocument()->where('type', 'quote')->first(),
                        'invoices' => $record->type === 'invoice' ? collect([$record]) : $record->derivedDocuments()
                            ->where('type', 'invoice')->latest('id')->get()->filter(fn ($invoice) => static::canView($invoice)),
                    ]),
                Section::make('Готовность к отправке')
                    ->icon('heroicon-o-shield-check')
                    ->columnSpanFull()
                    ->hidden(fn (CommercialDocument $record): bool => $record->retail_quick)
                    ->schema([
                        ViewEntry::make('readiness_overview')
                            ->hiddenLabel()
                            ->view('filament.commercial-documents.readiness-overview', fn (CommercialDocument $record): array => app(CommercialDocumentReadiness::class)->assessment($record))
                            ->columnSpanFull(),
                    ]),
                Section::make('Основания закупочной цены')
                    ->icon('heroicon-o-document-check')
                    ->columnSpanFull()
                    ->hidden(fn (CommercialDocument $record): bool => $record->retail_quick)
                    ->schema([
                        ViewEntry::make('purchase_price_sources')
                            ->hiddenLabel()
                            ->view('filament.commercial-documents.purchase-price-sources', function (CommercialDocument $record): array {
                                $record->loadMissing('items.product.purchasePriceSources.supplier');

                                return [
                                    'sources' => $record->items
                                        ->pluck('product.purchasePriceSources')
                                        ->flatten()
                                        ->filter()
                                        ->sortByDesc('confirmed_at')
                                        ->values(),
                                ];
                            })
                            ->columnSpanFull(),
                    ]),
                Section::make('Онлайн-предложение')
                    ->icon('heroicon-o-qr-code')
                    ->columns(['default' => 1, 'sm' => 2, 'xl' => 4])
                    ->columnSpanFull()
                    ->visible(fn (CommercialDocument $record): bool => $record->portalLinks()->exists())
                    ->schema([
                        TextEntry::make('portal_state')
                            ->label('Доступ')
                            ->badge()
                            ->state(function (CommercialDocument $record): string {
                                $link = $record->portalLinks()->latest('id')->first();
                                if (! $link || $link->revoked_at) {
                                    return 'Отозван';
                                }

                                return $link->expires_at->isPast() ? 'Срок ссылки истёк' : 'Активен';
                            })
                            ->color(fn (string $state): string => $state === 'Активен' ? 'success' : 'gray'),
                        TextEntry::make('portal_access_mode')->label('Кто может открыть')
                            ->state(fn (CommercialDocument $record): string => CommercialDocumentPortalLink::ACCESS_MODES[$record->portalLinks()->latest('id')->value('access_mode')] ?? 'Подтверждённое устройство'),
                        TextEntry::make('portal_views')
                            ->visible(fn (CommercialDocument $record): bool => ! $record->portalLinks()->latest('id')->first()?->isLinkAccess())
                            ->label('Просмотры')
                            ->state(fn (CommercialDocument $record): int => $record->portalEvents()->where('type', 'proposal_viewed')->count()),
                        TextEntry::make('portal_devices')
                            ->visible(fn (CommercialDocument $record): bool => ! $record->portalLinks()->latest('id')->first()?->isLinkAccess())
                            ->label('Подтверждённые устройства')
                            ->state(fn (CommercialDocument $record): int => $record->portalLinks()
                                ->withCount(['sessions' => fn ($query) => $query->whereNull('revoked_at')->where('expires_at', '>', now())])
                                ->latest('id')->first()?->sessions_count ?? 0),
                        TextEntry::make('portal_last_opened')
                            ->visible(fn (CommercialDocument $record): bool => ! $record->portalLinks()->latest('id')->first()?->isLinkAccess())
                            ->label('Последнее открытие')
                            ->state(fn (CommercialDocument $record) => $record->portalLinks()->max('last_opened_at'))
                            ->dateTime('d.m.Y H:i')
                            ->placeholder('Ещё не открывали'),
                        TextEntry::make('portal_url')
                            ->label('Ссылка для клиента')
                            ->state(function (CommercialDocument $record): string {
                                $link = $record->portalLinks()->whereNull('revoked_at')->latest('id')->first();

                                return $link ? app(CommercialDocumentPortal::class)->url($link) : '—';
                            })
                            ->copyable()
                            ->columnSpanFull(),
                        ViewEntry::make('portal_devices_list')
                            ->visible(fn (CommercialDocument $record): bool => ! $record->portalLinks()->latest('id')->first()?->isLinkAccess())
                            ->hiddenLabel()
                            ->view('filament.commercial-documents.portal-devices', function (CommercialDocument $record): array {
                                $link = $record->portalLinks()->latest('id')->first();

                                return [
                                    'sessions' => $link?->sessions()->latest('authorized_at')->get() ?? collect(),
                                ];
                            })
                            ->columnSpanFull(),
                        ViewEntry::make('portal_events_list')
                            ->hiddenLabel()
                            ->view('filament.commercial-documents.portal-events', fn (CommercialDocument $record): array => [
                                'events' => $record->portalEvents()
                                    ->with('session')
                                    ->latest('occurred_at')
                                    ->limit(50)
                                    ->get(),
                            ])
                            ->columnSpanFull(),
                    ]),
                Section::make('Документ и клиент')
                    ->icon('heroicon-o-document-text')
                    ->columns(['default' => 1, 'sm' => 2, '2xl' => 3])
                    ->columnSpan(['default' => 1, 'xl' => 6])
                    ->schema([
                        TextEntry::make('number')->label('Номер')->weight(FontWeight::Bold)->copyable(),
                        TextEntry::make('type')->label('Тип')->badge()
                            ->color(fn (string $state): string => $state === 'invoice' ? 'success' : 'info')
                            ->formatStateUsing(fn (string $state): string => CommercialDocument::TYPES[$state] ?? $state),
                        TextEntry::make('status')->label('Статус')->badge()
                            ->color(fn (string $state, CommercialDocument $record): string => $record->newerRevision() ? 'gray' : match ($state) {
                                'sent', 'accepted', 'paid' => 'success',
                                'rejected', 'cancelled' => 'danger',
                                'expired' => 'gray',
                                default => 'warning',
                            })
                            ->formatStateUsing(fn (CommercialDocument $record): string => self::displayStatus($record)),
                        TextEntry::make('follow_up_stage')->label('Стадия работы')->badge()->placeholder('Не задана')
                            ->hidden(fn (CommercialDocument $record): bool => $record->retail_quick)
                            ->formatStateUsing(fn (?string $state): string => CommercialDocument::FOLLOW_UP_STAGES[$state] ?? (string) $state),
                        TextEntry::make('last_contact_result')->label('Последний контакт')->badge()->placeholder('Не было')
                            ->hidden(fn (CommercialDocument $record): bool => $record->retail_quick)
                            ->formatStateUsing(fn (?string $state): string => CommercialDocument::CONTACT_RESULTS[$state] ?? (string) $state),
                        TextEntry::make('next_follow_up_at')->label('Следующий контакт')->dateTime('d.m.Y H:i', 'Europe/Minsk')->placeholder('Не назначен')
                            ->hidden(fn (CommercialDocument $record): bool => $record->retail_quick)
                            ->color(fn (CommercialDocument $record): string => $record->next_follow_up_at?->isPast() ? 'danger' : 'info'),
                        TextEntry::make('follow_up_note')->label('Договорённость / следующий шаг')->placeholder('Не заполнено')->columnSpan(2)
                            ->formatStateUsing(fn (?string $state): string => trim((string) $state, " \t\n\r\0\x0B,.;:–—-"))
                            ->visible(fn (CommercialDocument $record): bool => self::shouldShowStandaloneContactNote($record, $record->follow_up_note)),
                        ViewEntry::make('sent_mail_status')
                            ->view('filament.commercial-documents.sent-mail-status', fn (CommercialDocument $record): array => [
                                'document' => $record,
                                'messages' => app(CommercialDocumentSentMail::class)->candidates($record, auth()->user()),
                            ])->visible(fn (CommercialDocument $record): bool => $record->type === 'quote')
                            ->columnSpanFull(),
                        TextEntry::make('mailThread.subject')->label('Связанная переписка')->placeholder('Не связана')
                            ->formatStateUsing(fn (?string $state, CommercialDocument $record): ?string => ! $record->crm_mail_thread_id
                                ? null : ($record->mailThread?->mailbox?->isVisibleTo(auth()->user()) ? $state : 'Переписка недоступна'))
                            ->hidden(fn (CommercialDocument $record): bool => $record->retail_quick)
                            ->url(fn (CommercialDocument $record): ?string => $record->mailThread?->mailbox?->isVisibleTo(auth()->user())
                                ? CrmMailThreadResource::getUrl('view', ['record' => $record->mailThread])
                                : null)
                            ->color('primary'),
                        TextEntry::make('issued_at')->label('Дата')->date('d.m.Y'),
                        TextEntry::make('revision_number')->label('Редакция')->formatStateUsing(fn ($state): string => '№ '.($state ?: 1)),
                        TextEntry::make('client_company')->label('Компания')
                            ->visible(fn (CommercialDocument $record): bool => filled($record->client_company)),
                        TextEntry::make('client_legal_name')->label('Юридическое название')
                            ->visible(fn (CommercialDocument $record): bool => filled($record->client_legal_name)),
                        TextEntry::make('client_name')->label('Контакт')
                            ->visible(fn (CommercialDocument $record): bool => filled($record->client_name)),
                        TextEntry::make('client_email')->label('Email')->copyable()
                            ->visible(fn (CommercialDocument $record): bool => filled($record->client_email)),
                        TextEntry::make('client_phone')->label('Телефон')->copyable()
                            ->formatStateUsing(fn (?string $state): ?HtmlString => AdminPhoneLinks::render($state))->html()
                            ->visible(fn (CommercialDocument $record): bool => filled($record->client_phone)),
                        TextEntry::make('client_unp')->label('УНП / ИНН')->copyable()
                            ->visible(fn (CommercialDocument $record): bool => filled($record->client_unp)),
                        TextEntry::make('client_address')->label('Юридический адрес')->columnSpan(2)
                            ->visible(fn (CommercialDocument $record): bool => filled($record->client_address)),
                        TextEntry::make('outcome_reason')->label('Причина закрытия')
                            ->visible(fn (CommercialDocument $record): bool => filled($record->outcome_reason))
                            ->formatStateUsing(fn (?string $state): string => $state ? (CommercialDocument::OUTCOME_REASONS[$state] ?? $state) : '—'),
                        TextEntry::make('outcome_note')->label('Комментарий по результату')->columnSpan(2)
                            ->formatStateUsing(fn (?string $state): string => trim((string) $state, " \t\n\r\0\x0B,.;:–—-"))
                            ->visible(fn (CommercialDocument $record): bool => self::shouldShowStandaloneContactNote($record, $record->outcome_note)),
                        TextEntry::make('order.number')->label('Созданный заказ')
                            ->visible(fn (CommercialDocument $record): bool => $record->order !== null)
                            ->url(fn (CommercialDocument $record): ?string => $record->order
                                ? OrderResource::getUrl('view', ['record' => $record->order])
                                : null),
                        ViewEntry::make('contact_history_view')
                            ->label('История контактов')
                            ->view('filament.commercial-documents.contact-history')
                            ->columnSpanFull()
                            ->visible(fn (CommercialDocument $record): bool => filled($record->contact_history)),
                    ]),
                Section::make('Итого')->key('invoiceSummary')
                    ->headerActions([self::termsAction()])
                    ->icon('heroicon-o-calculator')
                    ->columns(2)
                    ->columnSpan(['default' => 1, 'xl' => 6])
                    ->schema([
                        TextEntry::make('subtotal')->label('Товары')->money(fn (CommercialDocument $record): string => $record->currency),
                        TextEntry::make('discount_total')->label('Скидка')->money(fn (CommercialDocument $record): string => $record->currency),
                        TextEntry::make('delivery_price')->label('Стоимость доставки')->money(fn (CommercialDocument $record): string => $record->currency),
                        TextEntry::make('total')->label('К оплате')->money(fn (CommercialDocument $record): string => $record->currency)->weight(FontWeight::Bold)->color('warning'),
                        TextEntry::make('net_total')->label('Без НДС')->money(fn (CommercialDocument $record): string => $record->currency)
                            ->visible(fn (CommercialDocument $record): bool => (bool) $record->calculation_method),
                        TextEntry::make('vat_total')->label('НДС по строкам')->money(fn (CommercialDocument $record): string => $record->currency)
                            ->visible(fn (CommercialDocument $record): bool => (bool) $record->calculation_method),
                        TextEntry::make('onec_invoice_number')->label('Счёт в 1С (заказ клиента)')
                            ->columnSpanFull()
                            ->color(fn (CommercialDocument $record): string => app(InvoiceAccounting::class)->shipmentColor($record))
                            ->state(fn (CommercialDocument $record): string => app(InvoiceAccounting::class)->exportStatus($record))
                            ->visible(fn (CommercialDocument $record): bool => $record->type === 'invoice'),
                        TextEntry::make('delivery_to_client')
                            ->label('Способ получения')
                            ->badge()
                            ->formatStateUsing(fn (bool $state, CommercialDocument $record): string => $state
                                ? 'Доставка до клиента'
                                : ((float) $record->delivery_price > 0 ? 'Доставка' : 'Самовывоз / не указано'))
                            ->color(fn (bool $state): string => $state ? 'info' : 'gray')
                            ->columnSpanFull(),
                        TextEntry::make('payment_terms')->label('Оплата')->columnSpanFull(),
                        TextEntry::make('delivery_terms')->label('Срок поставки')->columnSpanFull(),
                        TextEntry::make('notes')->label('Примечание')->columnSpanFull()
                            ->visible(fn (CommercialDocument $record): bool => filled($record->notes)),
                    ]),
                Section::make('Договоры')
                    ->icon('heroicon-o-document-check')
                    ->columnSpanFull()
                    ->visible(fn (CommercialDocument $record): bool => $record->availableContracts()->exists())
                    ->schema([
                        ViewEntry::make('contracts_history')
                            ->hiddenLabel()
                            ->view('filament.commercial-documents.contracts-history', fn (CommercialDocument $record): array => [
                                'specifications' => $record->specifications()->get()->keyBy('commercial_contract_id'),
                                'contracts' => $record->availableContracts()->with('creator')->get(),
                            ])
                            ->columnSpanFull(),
                    ]),
                Section::make('Позиции')
                    ->icon('heroicon-o-shopping-cart')
                    ->columnSpanFull()
                    ->schema([
                        ViewEntry::make('items_overview')
                            ->hiddenLabel()
                            ->view('filament.commercial-documents.items-table', fn (CommercialDocument $record): array => [
                                'items' => $record->items,
                                'report' => $record->type === 'invoice' ? app(InvoiceMargin::class)->report($record) : null,
                                'accounting' => (bool) $record->calculation_method,
                            ])
                            ->columnSpanFull(),
                    ]),
                Section::make('История и изменения редакций')
                    ->description('Все версии КП сохранены отдельно. Откройте любую редакцию или посмотрите, что изменилось в текущей.')
                    ->columnSpanFull()
                    ->visible(fn (CommercialDocument $record): bool => app(CommercialDocumentRevisionComparison::class)->history($record)->count() > 1)
                    ->schema([
                        ViewEntry::make('revision_comparison')->hiddenLabel()
                            ->view('filament.commercial-documents.revision-comparison', function (CommercialDocument $record): array {
                                $service = app(CommercialDocumentRevisionComparison::class);

                                return [
                                    'comparison' => $service->compare($record),
                                    'document' => $record,
                                    'history' => $service->history($record)->map(fn (CommercialDocument $revision): array => [
                                        'number' => $revision->number,
                                        'revision_number' => $revision->revision_number ?: 1,
                                        'status' => $revision->statusLabel(),
                                        'current' => $revision->is($record),
                                        'url' => self::getUrl('view', ['record' => $revision]),
                                    ])->all(),
                                ];
                            })
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('number')->label('Номер')->searchable()->sortable()->weight('bold')
                    ->description(fn (CommercialDocument $record): string => 'Редакция №'.($record->revision_number ?: 1)
                        .($record->retail_quick ? ' · Розница' : ($record->allow_unconfirmed_purchase_price ? ' · ⚠ Нет входной цены' : ''))),
                TextColumn::make('type')->label('Тип')->badge()->formatStateUsing(fn (string $state): string => match ($state) {
                    'quote' => 'КП',
                    'invoice' => 'Счёт',
                    default => CommercialDocument::TYPES[$state] ?? $state,
                })
                    ->color(fn (string $state): string => $state === 'invoice' ? 'success' : 'info'),
                TextColumn::make('issued_at')->label('Дата')->date('d.m.Y')->sortable(),
                TextColumn::make('client_display')->label('Клиент')->state(fn (CommercialDocument $record): string => $record->client_company ?: ($record->client_name ?: 'Не указан'))
                    ->searchable(['client_company', 'client_legal_name', 'client_name', 'client_unp'])
                    ->description(fn (CommercialDocument $record): ?string => collect([$record->client_phone, $record->client_email])->filter()->implode(' · ') ?: null),
                TextColumn::make('items_count')->label('Поз.')->counts('items')->alignCenter(),
                TextColumn::make('total')->label('Сумма')->money(fn (CommercialDocument $record): string => $record->currency)->sortable()->weight('bold'),
                TextColumn::make('status')->label('Статус')->badge()->formatStateUsing(fn (CommercialDocument $record): string => self::displayStatus($record))
                    ->color(fn (string $state, CommercialDocument $record): string => $record->newerRevision() ? 'gray' : match ($state) {
                        'sent', 'accepted', 'paid' => 'success',
                        'needs_revision' => 'warning',
                        'rejected', 'cancelled' => 'danger',
                        'expired' => 'gray',
                        default => 'warning'
                    }),
                TextColumn::make('onec_invoice_number')->label('Заказ 1С')
                    ->visible(fn ($livewire): bool => $livewire->activeTab === 'invoices')
                    ->searchable()->sortable()->placeholder('Не связан')
                    ->width('14rem')
                    ->description(fn (CommercialDocument $record): ?string => $record->onec_invoice_guid
                        ? app(InvoiceAccounting::class)->shipmentSummary($record) : null)
                    ->tooltip(fn (CommercialDocument $record): ?string => $record->onec_invoice_guid
                        ? app(InvoiceAccounting::class)->reconciliationStatus($record) : null)
                    ->color(fn (CommercialDocument $record): string => app(InvoiceAccounting::class)->shipmentColor($record)),
                TextColumn::make('follow_up_stage')->label('Стадия')->badge()->placeholder('—')
                    ->hidden(fn ($livewire): bool => $livewire->activeTab === 'invoices')
                    ->formatStateUsing(fn (?string $state): string => CommercialDocument::FOLLOW_UP_STAGES[$state] ?? (string) $state)
                    ->color(fn (?string $state): string => match ($state) {
                        'won' => 'success', 'lost' => 'danger', 'needs_revision' => 'warning',
                        'decision_pending', 'negotiation' => 'info', default => 'gray',
                    }),
                TextColumn::make('manager.name')->label('Менеджер')->placeholder('—')->limit(18)
                    ->tooltip(fn (CommercialDocument $record): ?string => $record->manager?->name),
                TextColumn::make('order.number')->label('Заказ')->placeholder('—')
                    ->url(fn (CommercialDocument $record): ?string => $record->order
                        ? OrderResource::getUrl('view', ['record' => $record->order])
                        : null)
                    ->toggleable(),
                TextColumn::make('control')
                    ->label('Контроль')
                    ->state(fn (CommercialDocument $record): string => $record->controlLabel())
                    ->url(fn (CommercialDocument $record): ?string => ($newer = $record->newerRevision())
                        ? self::getUrl('view', ['record' => $newer]) : null)
                    ->badge()
                    ->color(fn (CommercialDocument $record): string => match (true) {
                        in_array($record->controlLabel(), ['Просрочено'], true),
                        str_starts_with($record->controlLabel(), 'Просрочен контакт') => 'danger',
                        in_array($record->controlLabel(), ['Истекает сегодня', 'Создать заказ', 'Создать новую редакцию'], true) => 'warning',
                        $record->controlLabel() === '—' => 'gray',
                        default => $record->needsManagerControl() ? 'info' : 'gray',
                    }),
            ])
            ->filters([
                SelectFilter::make('type')->label('Тип')->options(CommercialDocument::TYPES),
                SelectFilter::make('status')->label('Статус')->options(CommercialDocument::STATUSES),
                SelectFilter::make('follow_up_stage')->label('Стадия работы')->options(CommercialDocument::FOLLOW_UP_STAGES),
                Filter::make('needs_control')
                    ->label('Требует действия')
                    ->query(fn (Builder $query): Builder => $query->currentRevision()->where('type', 'quote')->where(function (Builder $control): void {
                        $control->where(function (Builder $due): void {
                            $due->whereNotNull('next_follow_up_at')->where('next_follow_up_at', '<=', now());
                        })->orWhere('status', 'needs_revision')
                            ->orWhere(function (Builder $sent): void {
                                $sent->where('status', 'sent')->whereDate('valid_until', '<=', today()->addDays(3));
                            })->orWhere(function (Builder $accepted): void {
                                $accepted->where('status', 'accepted')->whereDoesntHave('order');
                            });
                    })),
            ])
            ->recordActions([
                RecordCommercialDocumentContactAction::make()
                    ->iconButton()
                    ->tooltip('Зафиксировать результат контакта'),
                Action::make('open_mail_thread')
                    ->label('Открыть переписку')
                    ->icon('heroicon-o-envelope-open')
                    ->iconButton()
                    ->tooltip('Открыть переписку')
                    ->color('gray')
                    ->visible(fn (CommercialDocument $record): bool => $record->mailThread !== null)
                    ->url(fn (CommercialDocument $record): string => CrmMailThreadResource::getUrl('view', [
                        'record' => $record->mailThread,
                    ])),
                ViewAction::make()
                    ->iconButton()
                    ->tooltip('Просмотреть документ'),
                EditAction::make()
                    ->iconButton()
                    ->tooltip('Редактировать документ')
                    ->visible(fn (CommercialDocument $record): bool => self::canEdit($record)),
                self::termsAction()->iconButton()->tooltip('Изменить условия счёта'),
                DeleteAction::make()
                    ->visible(fn (CommercialDocument $record): bool => self::canDelete($record))
                    ->iconButton()
                    ->tooltip('Удалить черновик')
                    ->modalHeading(fn (CommercialDocument $record): string => 'Удалить '.$record->number.'?')
                    ->modalDescription('Черновик и его позиции будут удалены без возможности восстановления.')
                    ->successNotificationTitle('Черновик удалён'),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCommercialDocuments::route('/'),
            'create' => CreateCommercialDocument::route('/create'),
            'view' => ViewCommercialDocument::route('/{record}'),
            'edit' => EditCommercialDocument::route('/{record}/edit'),
        ];
    }

    /** @param array<string, mixed> $pricing */
    private static function pricingInsightHtml(array $pricing): HtmlString
    {
        if (($pricing['status'] ?? null) !== 'ready') {
            return new HtmlString('<span class="text-sm text-gray-500">'.e((string) ($pricing['label'] ?? 'Нет данных')).'</span>');
        }

        $market = (array) ($pricing['market'] ?? []);
        $parts = [
            '<strong>Оценка:</strong> '.e((string) $pricing['label']).($pricing['quote_market_delta_percent'] !== null ? ' ('.number_format((float) $pricing['quote_market_delta_percent'], 1, ',', ' ').'% к медиане)' : ''),
            $pricing['purchase_price'] !== null ? '<strong>Закупка:</strong> '.self::money($pricing['purchase_price']) : '<strong>Закупка:</strong> нет данных',
            filled($pricing['purchase_price_source'] ?? null) ? '<strong>Источник закупки:</strong> '.e((string) $pricing['purchase_price_source']) : null,
            $pricing['margin_byn'] !== null ? '<strong>Маржа:</strong> '.self::money($pricing['margin_byn']).' / '.number_format((float) $pricing['margin_percent'], 1, ',', ' ').'%' : '<strong>Маржа:</strong> нет данных',
            ($market['status'] ?? null) === 'ready'
                ? '<strong>Рынок:</strong> '.self::money($market['minimum']).'–'.self::money($market['maximum']).', медиана '.self::money($market['median']).' ('.(int) $market['sources_count'].' ист.)'
                : '<strong>Рынок:</strong> '.e((string) ($market['reason'] ?? 'недостаточно подтверждённых данных')),
            $pricing['recommended_price'] !== null
                ? '<strong>Ориентир:</strong> '.self::money($pricing['recommended_price']).' — только рекомендация, цена не меняется автоматически'
                : ($pricing['minimum_safe_price'] !== null ? '<strong>Минимум для маржи:</strong> '.self::money($pricing['minimum_safe_price']) : null),
        ];

        return new HtmlString('<div class="space-y-1 text-sm">'.collect($parts)->filter()->map(fn (string $part): string => '<div>'.$part.'</div>')->implode('').'</div>');
    }

    /** @param array<string, mixed> $pricing */
    private static function pricingInsightText(array $pricing): string
    {
        if (($pricing['status'] ?? null) !== 'ready') {
            return (string) ($pricing['label'] ?? 'Нет данных');
        }

        $market = (array) ($pricing['market'] ?? []);
        $parts = [
            'Оценка: '.(string) $pricing['label'].($pricing['quote_market_delta_percent'] !== null ? ' ('.number_format((float) $pricing['quote_market_delta_percent'], 1, ',', ' ').'% к медиане)' : ''),
            $pricing['purchase_price'] !== null ? 'Закупка: '.self::money($pricing['purchase_price']) : 'Закупка: нет данных',
            filled($pricing['purchase_price_source'] ?? null) ? 'Источник закупки: '.(string) $pricing['purchase_price_source'] : null,
            $pricing['margin_byn'] !== null ? 'Маржа: '.self::money($pricing['margin_byn']).' / '.number_format((float) $pricing['margin_percent'], 1, ',', ' ').'%' : 'Маржа: нет данных',
            ($market['status'] ?? null) === 'ready'
                ? 'Рынок: '.self::money($market['minimum']).'–'.self::money($market['maximum']).', медиана '.self::money($market['median']).', источников '.(int) $market['sources_count']
                : 'Рынок: '.(string) ($market['reason'] ?? 'недостаточно подтверждённых данных'),
            $pricing['recommended_price'] !== null
                ? 'Безопасный ориентир: '.self::money($pricing['recommended_price']).'. Цена не изменена.'
                : ($pricing['minimum_safe_price'] !== null ? 'Минимум для допустимой маржи: '.self::money($pricing['minimum_safe_price']) : null),
        ];

        return collect($parts)->filter()->implode("\n");
    }

    private static function money(float|int|string $value): string
    {
        return number_format((float) $value, 2, ',', ' ').' BYN';
    }

    private static function updateLineTotal(callable $get, callable $set): void
    {
        $gross = (float) ($get('quantity') ?: 0) * (float) ($get('unit_price') ?: 0);
        $discount = (float) ($get('discount_percent') ?: 0);
        $set('line_total', round($gross * (1 - ($discount / 100)), 2));
    }

    /** @return array<int, string> */
    private static function searchCounterparties(string $search): array
    {
        $search = trim($search);
        $normalizedEmail = mb_strtolower($search);
        $normalizedPhone = PhoneNumber::normalize($search);

        return CrmCounterparty::query()
            ->where(function (Builder $query) use ($search, $normalizedEmail, $normalizedPhone): void {
                $query->where('name', 'like', "%{$search}%")
                    ->orWhere('public_name', 'like', "%{$search}%")
                    ->orWhere('legal_name', 'like', "%{$search}%")
                    ->orWhere('unp', 'like', "%{$search}%")
                    ->orWhereHas('contactPoints', function (Builder $points) use ($normalizedEmail, $normalizedPhone): void {
                        $points->where('normalized_value', 'like', "%{$normalizedEmail}%");
                        if ($normalizedPhone) {
                            $points->orWhere('normalized_value', 'like', "%{$normalizedPhone}%");
                        }
                    });
            })
            ->limit(30)
            ->get()
            ->mapWithKeys(fn (CrmCounterparty $counterparty): array => [
                $counterparty->id => self::formatCounterpartyLabel($counterparty),
            ])
            ->all();
    }

    private static function counterpartyOptionLabel(mixed $value): ?string
    {
        $counterparty = CrmCounterparty::query()->find($value);

        return $counterparty ? self::formatCounterpartyLabel($counterparty) : null;
    }

    private static function formatCounterpartyLabel(CrmCounterparty $counterparty): string
    {
        return $counterparty->name.($counterparty->unp ? ' · УНП '.$counterparty->unp : '');
    }

    private static function fillClientFromCounterparty(mixed $value, Set $set): void
    {
        if (! $value) {
            $set('crm_contact_id', null);

            return;
        }

        $counterparty = CrmCounterparty::query()
            ->with(['contactPoints', 'contacts.contactPoints'])
            ->find($value);
        if (! $counterparty) {
            return;
        }

        $contact = $counterparty->contacts->firstWhere('is_primary', true) ?? $counterparty->contacts->first();
        $points = $contact?->contactPoints->isNotEmpty() ? $contact->contactPoints : $counterparty->contactPoints;

        $set('crm_contact_id', $contact?->id);
        $set('client_company', $counterparty->type === 'organization' ? ($counterparty->public_name ?: $counterparty->name) : null);
        $set('client_legal_name', $counterparty->type === 'organization' ? ($counterparty->legal_name ?: $counterparty->name) : null);
        $set('client_name', $contact?->full_name ?: ($counterparty->type === 'person' ? $counterparty->name : null));
        $set('client_email', $points->firstWhere('type', 'email')?->value);
        $set('client_phone', $points->firstWhere('type', 'phone')?->value);
        $set('client_unp', $counterparty->unp);
        $set('client_address', $counterparty->legal_address ?: ($counterparty->actual_address ?: $counterparty->postal_address));
        $set('client_default_discount_percent', (float) $counterparty->commercial_discount_percent);
        if (filled($counterparty->commercial_payment_terms)) {
            $set('payment_terms', $counterparty->commercial_payment_terms);
        }
        if (filled($counterparty->commercial_delivery_terms)) {
            $set('delivery_terms', $counterparty->commercial_delivery_terms);
        }
        $set('currency', $counterparty->commercial_currency ?: 'BYN');
    }

    /** @return array<int, string> */
    private static function contactOptions(mixed $counterpartyId): array
    {
        if (! $counterpartyId) {
            return [];
        }

        return CrmContact::query()
            ->where('counterparty_id', $counterpartyId)
            ->where('is_active', true)
            ->with('contactPoints')
            ->orderByDesc('is_primary')
            ->orderBy('full_name')
            ->get()
            ->mapWithKeys(function (CrmContact $contact): array {
                $details = $contact->contactPoints
                    ->where('is_active', true)
                    ->pluck('value')
                    ->take(2)
                    ->implode(' · ');

                return [$contact->id => $contact->full_name.($details ? ' · '.$details : '')];
            })
            ->all();
    }

    private static function contactOptionLabel(mixed $value, mixed $counterpartyId): ?string
    {
        if (! $value || ! $counterpartyId) {
            return null;
        }

        $contact = CrmContact::query()
            ->where('counterparty_id', $counterpartyId)
            ->with('contactPoints')
            ->find($value);
        if (! $contact) {
            return null;
        }

        $details = $contact->contactPoints
            ->where('is_active', true)
            ->pluck('value')
            ->take(2)
            ->implode(' · ');

        return $contact->full_name.($details ? ' · '.$details : '');
    }

    private static function fillClientFromContact(mixed $value, Set $set, mixed $counterpartyId): void
    {
        $contact = ($value && $counterpartyId)
            ? CrmContact::query()->where('counterparty_id', $counterpartyId)->with('contactPoints')->find($value)
            : null;
        if (! $contact) {
            return;
        }

        $points = $contact->contactPoints->where('is_active', true);
        $set('client_name', $contact->full_name);
        $set('client_email', $points->firstWhere('type', 'email')?->value);
        $set('client_phone', $points->firstWhere('type', 'phone')?->value);
    }

    private static function shouldShowStandaloneContactNote(CommercialDocument $record, ?string $note): bool
    {
        $normalizedNote = self::normalizeContactNote($note);
        if ($normalizedNote === '') {
            return false;
        }

        return ! collect($record->contact_history ?? [])->contains(
            fn (mixed $entry): bool => is_array($entry)
                && self::normalizeContactNote($entry['note'] ?? null) === $normalizedNote,
        );
    }

    private static function normalizeContactNote(?string $note): string
    {
        return mb_strtolower(trim((string) $note, " \t\n\r\0\x0B,.;:–—-"));
    }
}
