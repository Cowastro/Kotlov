<?php

namespace App\Filament\Resources\CrmCounterparties;

use App\Filament\Resources\B2bClients\B2bClientResource;
use App\Filament\Resources\CommercialDocuments\CommercialDocumentResource;
use App\Filament\Resources\CrmCounterparties\Pages\CreateCrmCounterparty;
use App\Filament\Resources\CrmCounterparties\Pages\EditCrmCounterparty;
use App\Filament\Resources\CrmCounterparties\Pages\ListCrmCounterparties;
use App\Filament\Resources\CrmCounterparties\Pages\ViewCrmCounterparty;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\CommercialDocument;
use App\Models\CrmCounterparty;
use App\Models\Order;
use App\Models\User;
use App\Services\B2bCounterpartyConverter;
use App\Services\PartnerOnboardingService;
use App\Support\AdminPhoneLinks;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

class CrmCounterpartyResource extends Resource
{
    protected static ?string $model = CrmCounterparty::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static ?string $navigationLabel = 'Контрагенты';

    protected static ?string $modelLabel = 'контрагент';

    protected static ?string $pluralModelLabel = 'Контрагенты';

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $globalSearchSort = -40;

    protected static ?int $navigationSort = 1;

    public static function getNavigationGroup(): ?string
    {
        return 'CRM';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes([
            SoftDeletingScope::class,
        ])->with('b2bClient');
    }

    public static function createB2bClientAction(): Action
    {
        return Action::make('createB2bClient')
            ->label('Создать B2B-клиента')
            ->icon('heroicon-o-building-storefront')
            ->color('success')
            ->visible(fn (CrmCounterparty $record): bool => ! $record->trashed() && ! $record->b2bClient()->exists())
            ->modalHeading('Создать B2B-доступ из контрагента')
            ->modalDescription('Будут созданы и связаны аккаунт сайта и B2B-карточка. Повторное создание дублей запрещено.')
            ->fillForm(fn (CrmCounterparty $record): array => [
                'email' => app(B2bCounterpartyConverter::class)->suggestedEmail($record),
            ])
            ->schema([
                TextInput::make('email')
                    ->label('Email для входа партнёра')
                    ->email()
                    ->required(),
            ])
            ->action(function (CrmCounterparty $record, array $data): void {
                $profile = app(B2bCounterpartyConverter::class)->convert($record, $data['email']);

                Notification::make()
                    ->success()
                    ->title('B2B-клиент создан и связан')
                    ->body($profile->contact_email.' · статус «Новая заявка»')
                    ->send();
            });
    }

    public static function openB2bClientAction(): Action
    {
        return Action::make('openB2bClient')
            ->label('Открыть B2B-клиента')
            ->icon('heroicon-o-arrow-top-right-on-square')
            ->color('info')
            ->visible(fn (CrmCounterparty $record): bool => $record->b2bClient()->exists())
            ->url(fn (CrmCounterparty $record): string => B2bClientResource::getUrl('edit', [
                'record' => $record->b2bClient()->firstOrFail(),
            ]));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Карточка контрагента')->columns(3)->schema([
                TextInput::make('name')->label('Название / имя')->required()->maxLength(255)->columnSpan(2),
                Select::make('type')->label('Тип')->options(CrmCounterparty::TYPES)->required()->default('organization'),
                Select::make('classification')->label('Категория контрагента')->options(CrmCounterparty::CLASSIFICATIONS)
                    ->helperText('Кем является контрагент: розничный клиент, B2B-партнёр, поставщик и т. п.')
                    ->required()->default('unclassified'),
                Select::make('business_unit')->label('Подразделение / канал продаж')->options(CrmCounterparty::BUSINESS_UNITS)
                    ->helperText('Кто ведёт контрагента: розница СБГ.by или опт/B2B СанБизнесГруп. Это не тип клиента.')
                    ->required()->default('wholesale'),
                Select::make('status')->label('Статус')->options(CrmCounterparty::STATUSES)->required()->default('active'),
                TextInput::make('legal_name')->label('Юридическое название')->maxLength(255)->columnSpan(2),
                TextInput::make('public_name')->label('Публичное название')->maxLength(255)->columnSpan(2),
                TextInput::make('unp')->label('УНП / ИНН')->maxLength(32),
                Select::make('responsible_user_id')->label('Ответственный')
                    ->options(fn (): array => User::query()->whereIn('role', ['admin', 'manager', 'sales_manager'])
                        ->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()->preload(),
                TextInput::make('website')->label('Сайт')->url()->maxLength(255),
                TextInput::make('business_region')->label('Бизнес-регион 1С')->maxLength(255),
                TextInput::make('one_c_manager_name')->label('Менеджер в 1С')->maxLength(255),
                Textarea::make('legal_address')->label('Адрес')->rows(2)->columnSpanFull(),
                Textarea::make('notes')->label('Общая информация / особенности работы')->rows(4)->columnSpanFull(),
            ]),
            Section::make('Общие телефоны и электронная почта')->schema([
                Repeater::make('contactPoints')->relationship()->label('Каналы связи организации')->columns(5)
                    ->schema([
                        Select::make('type')->label('Тип')->options(['phone' => 'Телефон', 'email' => 'Email'])->required(),
                        TextInput::make('value')->label('Телефон / email')->required()->maxLength(255)->columnSpan(2),
                        TextInput::make('label')->label('Комментарий')->maxLength(100),
                        Toggle::make('is_primary')->label('Основной'),
                        Toggle::make('is_active')->label('Активен')->default(true),
                    ])->defaultItems(0)->addActionLabel('Добавить телефон или email')->reorderable(false),
            ]),
            Section::make('Коммерческие условия')
                ->description('Эти значения автоматически подставляются в новые КП этого клиента и остаются доступными для проверки менеджером.')
                ->columns(3)
                ->schema([
                    TextInput::make('commercial_discount_percent')
                        ->label('Стандартная скидка, %')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(100)
                        ->default(0),
                    Select::make('commercial_currency')
                        ->label('Валюта КП')
                        ->options(['BYN' => 'BYN'])
                        ->default('BYN')
                        ->required(),
                    TextInput::make('commercial_payment_terms')
                        ->label('Условия оплаты')
                        ->placeholder('Например: 50% предоплата, 50% перед отгрузкой')
                        ->maxLength(255),
                    TextInput::make('commercial_delivery_terms')
                        ->label('Условия и срок поставки')
                        ->placeholder('Например: 3–5 рабочих дней после оплаты')
                        ->maxLength(255)
                        ->columnSpan(2),
                    Textarea::make('commercial_note')
                        ->label('Внутренние указания менеджеру')
                        ->helperText('Не печатаются в PDF и не отправляются клиенту.')
                        ->rows(3)
                        ->columnSpanFull(),
                ]),
            Section::make('Реквизиты для договоров')
                ->description('Подставляются в договоры автоматически. Перед первым использованием проверьте данные.')
                ->columns(3)
                ->schema([
                    TextInput::make('authorized_representative')->label('ФИО подписанта'),
                    TextInput::make('representative_position')->label('Должность'),
                    TextInput::make('authority_basis')->label('Действует на основании'),
                    TextInput::make('bank_iban')->label('IBAN')->columnSpan(2),
                    TextInput::make('bank_bic')->label('BIC'),
                    TextInput::make('bank_name')->label('Банк')->columnSpanFull(),
                    Textarea::make('postal_address')->label('Почтовый адрес')->rows(2)->columnSpanFull(),
                ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Контрагент')->columns(3)->schema([
                TextEntry::make('name')->label('Название')->weight('bold'),
                TextEntry::make('classification')->label('Категория')->badge()
                    ->formatStateUsing(fn (string $state): string => CrmCounterparty::CLASSIFICATIONS[$state] ?? $state),
                TextEntry::make('business_unit')->label('Направление')
                    ->formatStateUsing(fn (string $state): string => CrmCounterparty::BUSINESS_UNITS[$state] ?? $state),
                TextEntry::make('legal_name')->label('Юридическое название')->placeholder('—'),
                TextEntry::make('unp')->label('УНП / ИНН')->placeholder('—'),
                TextEntry::make('phones_list')->label('Телефоны')->placeholder('—')->copyable()
                    ->formatStateUsing(fn (?string $state): ?HtmlString => AdminPhoneLinks::renderList($state))->html(),
                TextEntry::make('emails_list')->label('Email')->placeholder('—')->copyable(),
                TextEntry::make('responsibleUser.name')->label('Ответственный')->placeholder('Не назначен'),
                TextEntry::make('source')->label('Источник лида')->badge()
                    ->formatStateUsing(fn (string $state): string => CrmCounterparty::SOURCES[$state] ?? $state),
                TextEntry::make('contacts_count')->label('Контактных лиц')->state(fn (CrmCounterparty $record): int => $record->contacts()->count()),
                TextEntry::make('calls_count')->label('Звонков')->state(fn (CrmCounterparty $record): int => $record->calls()->count()),
                TextEntry::make('mail_threads_count')->label('Переписок')->state(fn (CrmCounterparty $record): int => $record->mailThreads()->visibleTo(auth()->user())->count()),
                TextEntry::make('commercial_documents_count')->label('КП и счетов')->state(fn (CrmCounterparty $record): int => $record->commercialDocuments()->count()),
                TextEntry::make('orders_count')->label('Заказов')->state(fn (CrmCounterparty $record): int => $record->orders()->count()),
                TextEntry::make('external_identities_count')->label('Связей с 1С')
                    ->state(fn (CrmCounterparty $record): int => $record->externalIdentities()->count()),
                TextEntry::make('one_c_manager_name')->label('Менеджер в 1С')->placeholder('Не указан'),
                TextEntry::make('notes')->label('Примечание')->placeholder('—')->columnSpanFull(),
            ]),
            Section::make('Коммерческие условия')->columns(3)->schema([
                TextEntry::make('commercial_discount_percent')->label('Стандартная скидка')->suffix('%'),
                TextEntry::make('commercial_currency')->label('Валюта КП')->placeholder('BYN'),
                TextEntry::make('commercial_payment_terms')->label('Оплата')->placeholder('Общие условия'),
                TextEntry::make('commercial_delivery_terms')->label('Поставка')->placeholder('Общие условия')->columnSpan(2),
                TextEntry::make('commercial_note')->label('Указания менеджеру')->placeholder('—')->columnSpanFull(),
            ]),
            Section::make('Коммерческие предложения и счета')->schema([
                RepeatableEntry::make('commercialDocuments')
                    ->label('')
                    ->schema([
                        TextEntry::make('number')
                            ->label('Документ')
                            ->weight('bold')
                            ->url(fn ($record): string => CommercialDocumentResource::getUrl('view', ['record' => $record])),
                        TextEntry::make('issued_at')->label('Дата')->date('d.m.Y'),
                        TextEntry::make('type')->label('Тип')->badge()
                            ->formatStateUsing(fn (string $state): string => CommercialDocument::TYPES[$state] ?? $state),
                        TextEntry::make('status')->label('Статус')->badge()
                            ->formatStateUsing(fn (string $state): string => CommercialDocument::STATUSES[$state] ?? $state),
                        TextEntry::make('total')->label('Сумма')->money('BYN'),
                        TextEntry::make('manager.name')->label('Менеджер')->placeholder('—'),
                    ])
                    ->columns(6),
            ]),
            Section::make('Заказы клиента')->schema([
                RepeatableEntry::make('orders')
                    ->label('')
                    ->schema([
                        TextEntry::make('number')
                            ->label('Заказ')
                            ->weight('bold')
                            ->url(fn ($record): string => OrderResource::getUrl('view', ['record' => $record])),
                        TextEntry::make('created_at')->label('Дата')->dateTime('d.m.Y H:i', 'Europe/Minsk'),
                        TextEntry::make('status')->label('Статус')->badge()
                            ->formatStateUsing(fn (string $state): string => Order::STATUSES[$state] ?? $state),
                        TextEntry::make('payment_status')->label('Оплата')->badge()
                            ->formatStateUsing(fn (?string $state, Order $record): string => $record->paymentStatusLabel()),
                        TextEntry::make('total')->label('Сумма')->money('BYN'),
                        TextEntry::make('onec_order_number')->label('Номер 1С')->placeholder('Ещё не передан'),
                    ])
                    ->columns(6),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        $table->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['contactPoints', 'responsibleUser']));

        return $table->stackedOnMobile()->columns([
            TextColumn::make('name')->label('Контрагент')->searchable()->sortable()->weight('bold')
                ->description(fn (CrmCounterparty $record): ?string => $record->legal_name)
                ->width('22rem')
                ->grow(false)
                ->wrap(),
            TextColumn::make('classification')->label('Категория')->badge()->sortable()
                ->formatStateUsing(fn (string $state): string => CrmCounterparty::CLASSIFICATIONS[$state] ?? $state)
                ->color(fn (string $state): string => match ($state) {
                    'b2b_partner' => 'success', 'b2b_prospect' => 'info', 'retail' => 'warning',
                    'supplier' => 'primary', 'unclassified' => 'danger', default => 'gray',
                }),
            TextColumn::make('business_unit')->label('Направление')->badge()
                ->formatStateUsing(fn (string $state): string => CrmCounterparty::BUSINESS_UNITS[$state] ?? $state),
            TextColumn::make('source')->label('Источник')->badge()->sortable()
                ->formatStateUsing(fn (string $state): string => CrmCounterparty::SOURCES[$state] ?? $state)
                ->color(fn (string $state): string => match ($state) {
                    'email' => 'info', 'telephony' => 'success',
                    '1c_trade', '1c_accounting' => 'warning', default => 'gray',
                }),
            TextColumn::make('unp')->label('УНП')->searchable()->placeholder('—')->copyable(),
            TextColumn::make('phones_list')->label('Телефоны')->copyable()->placeholder('—')
                ->formatStateUsing(fn (?string $state): ?HtmlString => AdminPhoneLinks::renderList($state))->html()
                ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas(
                    'contactPoints',
                    fn (Builder $points): Builder => $points->where('type', 'phone')->where('value', 'like', "%{$search}%"),
                )),
            TextColumn::make('emails_list')->label('Email')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('contacts_count')->label('Контакты')->counts('contacts')->sortable(),
            TextColumn::make('responsibleUser.name')->label('Ответственный')->placeholder('Не назначен'),
            TextColumn::make('status')->label('Статус')->badge()
                ->formatStateUsing(fn (string $state): string => CrmCounterparty::STATUSES[$state] ?? $state),
            TextColumn::make('updated_at')->label('Обновлено')->dateTime('d.m.Y H:i', 'Europe/Minsk')->sortable(),
        ])->filters([
            SelectFilter::make('classification')->label('Категория')->options(CrmCounterparty::CLASSIFICATIONS),
            SelectFilter::make('business_unit')->label('Направление')->options(CrmCounterparty::BUSINESS_UNITS),
            SelectFilter::make('status')->label('Статус')->options(CrmCounterparty::STATUSES),
            SelectFilter::make('source')->label('Источник')->options(CrmCounterparty::SOURCES),
            SelectFilter::make('responsible_user_id')->label('Ответственный')->relationship('responsibleUser', 'name')->searchable()->preload(),
            TrashedFilter::make()->label('Корзина'),
        ])->recordActions([
            ActionGroup::make([
                static::createB2bClientAction(),
                static::openB2bClientAction(),
                ViewAction::make()
                    ->label('Открыть карточку')
                    ->icon('heroicon-o-eye'),
                EditAction::make()
                    ->label('Редактировать')
                    ->icon('heroicon-o-pencil-square')
                    ->visible(fn (CrmCounterparty $record): bool => ! $record->trashed()),
                Action::make('deleteSpam')
                    ->label('Удалить как спам')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->visible(fn (CrmCounterparty $record): bool => $record->status === 'lead')
                    ->requiresConfirmation()
                    ->modalHeading('Удалить спам-лид?')
                    ->modalDescription('Карточка исчезнет из общего списка, но её можно будет восстановить через фильтр «Корзина».')
                    ->action(function (CrmCounterparty $record): void {
                        $record->delete();
                        Notification::make()->success()->title('Лид перемещён в корзину')->send();
                    }),
                Action::make('restore')
                    ->label('Восстановить')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('success')
                    ->visible(fn (CrmCounterparty $record): bool => $record->trashed())
                    ->requiresConfirmation()
                    ->action(function (CrmCounterparty $record): void {
                        $record->restore();
                        Notification::make()->success()->title('Контрагент восстановлен')->send();
                    }),
            ])
                ->label('Действия')
                ->icon('heroicon-m-ellipsis-vertical')
                ->iconButton()
                ->tooltip('Действия'),
        ])->toolbarActions([
            BulkActionGroup::make([
                BulkAction::make('invitePartners')
                    ->label('Пригласить в партнёры KOTLOV')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalDescription('Каждому выбранному контрагенту с e-mail уйдёт письмо с личной ссылкой на анкету партнёра. Уже подключённые B2B-клиенты пропускаются.')
                    ->action(function (Collection $records): void {
                        $service = app(PartnerOnboardingService::class);
                        $sent = $records->filter(fn (CrmCounterparty $record): bool => $service->inviteCounterparty($record, auth()->user()) !== null)->count();

                        Notification::make()
                            ->success()
                            ->title('Приглашения отправлены')
                            ->body("Отправлено: {$sent}. Без e-mail или уже подключены: ".($records->count() - $sent).'.')
                            ->send();
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('deleteSpam')
                    ->label('Удалить лиды как спам')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('В корзину попадут только выбранные записи со статусом «Новый лид». Активные контрагенты затронуты не будут.')
                    ->action(function (Collection $records): void {
                        $leads = $records->filter(fn (CrmCounterparty $record): bool => $record->status === 'lead');
                        $leads->each->delete();

                        Notification::make()
                            ->success()
                            ->title('Лиды перемещены в корзину')
                            ->body("Удалено: {$leads->count()}. Пропущено активных: ".($records->count() - $leads->count()).'.')
                            ->send();
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('restoreSelected')
                    ->label('Восстановить выбранные')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('success')
                    ->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        $records->each(fn (CrmCounterparty $record) => $record->restore());
                        Notification::make()->success()->title('Выбранные карточки восстановлены')->send();
                    })
                    ->deselectRecordsAfterCompletion(),
            ]),
        ])->defaultSort('updated_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCrmCounterparties::route('/'),
            'create' => CreateCrmCounterparty::route('/create'),
            'view' => ViewCrmCounterparty::route('/{record}'),
            'edit' => EditCrmCounterparty::route('/{record}/edit'),
        ];
    }
}
