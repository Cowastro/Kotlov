<?php

namespace App\Filament\Resources\CrmMailThreads;

use App\Filament\Resources\CommercialDocuments\CommercialDocumentResource;
use App\Filament\Resources\CrmCounterparties\CrmCounterpartyResource;
use App\Filament\Resources\CrmMailThreads\Actions\AssignMailThreadAction;
use App\Filament\Resources\CrmMailThreads\Actions\MailRowActions;
use App\Filament\Resources\CrmMailThreads\Actions\ManageMailThreadNotesAction;
use App\Filament\Resources\CrmMailThreads\Actions\OfficeAssistantActions;
use App\Filament\Resources\CrmMailThreads\Pages\EditCrmMailThread;
use App\Filament\Resources\CrmMailThreads\Pages\ListCrmMailThreads;
use App\Filament\Resources\CrmMailThreads\Pages\ViewCrmMailThread;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Suppliers\SupplierResource;
use App\Models\Category;
use App\Models\CommercialDocument;
use App\Models\CrmContact;
use App\Models\CrmContactPoint;
use App\Models\CrmMailAssessment;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\User;
use App\Services\CommercialDocuments\MailQuoteHandoff;
use App\Services\CommercialDocuments\QuickCommercialOfferSaver;
use App\Services\CommercialDocuments\QuickCommercialOfferService;
use App\Services\CrmMail\CrmMailClientContext;
use App\Services\CrmMail\CrmMailMessagePreview;
use App\Services\CrmMail\CrmMailSender;
use App\Services\CrmMail\SupplierRequestMailDraftService;
use App\Services\Market\MarketWebResearchService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Throwable;

class CrmMailThreadResource extends Resource
{
    protected static ?string $model = CrmMailThread::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static ?string $navigationLabel = 'Почта';

    protected static ?string $modelLabel = 'переписка';

    protected static ?string $pluralModelLabel = 'Почта и лиды';

    protected static ?string $recordTitleAttribute = 'subject';

    protected static ?int $navigationSort = 1;

    public static function getNavigationGroup(): ?string
    {
        return 'Почта и лиды';
    }

    public static function getNavigationBadge(): ?string
    {
        $count = CrmMailMessage::query()
            ->visibleTo(auth()->user())
            ->unreadFor(auth()->id())
            ->whereHas('thread', fn (Builder $query): Builder => $query
                ->whereNotIn('status', ['draft', 'spam', 'closed']))
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'danger';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'mailbox', 'assignedUser', 'counterparty', 'contact',
            'messages' => fn ($query) => $query
                ->reorder()
                ->orderByDesc('received_at')
                ->orderByDesc('id'),
            'latestMessage', 'commercialDocuments', 'supplierOrderRequest.order',
            'supplierOrderRequest.supplier.crmCounterparty', 'product', 'supplier',
        ])->visibleTo(auth()->user())->withPersonalUnreadCount(auth()->id());
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return static::getEloquentQuery()->withTrashed();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Обработка лида')->columns(2)->schema([
                Select::make('status')->label('Статус')->options(CrmMailThread::STATUSES)->required(),
                Select::make('priority')->label('Приоритет')->options(CrmMailThread::PRIORITIES)->required(),
                Select::make('sales_stage')->label('Стадия потенциальной сделки')
                    ->options(CrmMailThread::SALES_STAGES)->placeholder('Не является сделкой')->nullable(),
                DateTimePicker::make('next_follow_up_at')->label('Следующий контроль')
                    ->seconds(false)->native(false)->nullable(),
                Select::make('assigned_user_id')->label('Ответственный')
                    ->options(fn (): array => User::query()->crmStaff()
                        ->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()->nullable(),
                Select::make('crm_counterparty_id')->label('Контрагент CRM')
                    ->relationship('counterparty', 'name')->searchable()->preload()->nullable(),
                Select::make('crm_contact_id')->label('Контактное лицо')
                    ->options(fn (): array => CrmContact::query()->with('counterparty')->orderBy('full_name')->get()
                        ->mapWithKeys(fn (CrmContact $contact): array => [
                            $contact->id => $contact->full_name.($contact->counterparty ? ' — '.$contact->counterparty->name : ''),
                        ])->all())
                    ->searchable()->nullable(),
                Textarea::make('manager_note')->label('Итог / следующий шаг')->rows(4)->maxLength(3000)->columnSpanFull(),
                Textarea::make('follow_up_note')->label('Что сделать при следующем контакте')
                    ->rows(3)->maxLength(3000)->columnSpanFull(),
            ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            ViewEntry::make('dot_recommendation')->hiddenLabel()->view('filament.dot-review.thread')->columnSpanFull(),
            ViewEntry::make('mail_meaning')->hiddenLabel()->view('filament.infolists.mail-meaning')->columnSpanFull()->visible(fn (CrmMailThread $record): bool => config('mail_intent.enabled') || CrmMailAssessment::where('thread_id', $record->id)->exists()),
            ViewEntry::make('virtual_assistant')->hiddenLabel()->view('filament.infolists.virtual-assistant')->columnSpanFull()->visible(fn (): bool => config('office_assistant.enabled')),
            ViewEntry::make('deal_correspondence')->hiddenLabel()->view('filament.crm-mail.deal-correspondence')->columnSpanFull(),
            Section::make('Связанные запросы')
                ->visible(fn (CrmMailThread $record): bool => $record->source_thread_id !== null || $record->splitRequests()->exists())
                ->schema([
                    TextEntry::make('sourceThread.subject')
                        ->label('Исходная переписка')
                        ->visible(fn (CrmMailThread $record): bool => $record->sourceThread()->visibleTo(auth()->user())->exists())
                        ->url(fn (CrmMailThread $record): string => self::getUrl('view', ['record' => $record->source_thread_id])),
                    RepeatableEntry::make('splitRequests')
                        ->label('Выделенные новые запросы')
                        ->state(fn (CrmMailThread $record) => $record->splitRequests()->visibleTo(auth()->user())->get())
                        ->schema([
                            TextEntry::make('subject')->hiddenLabel()
                                ->url(fn (CrmMailThread $record): string => self::getUrl('view', ['record' => $record])),
                        ]),
                ]),
            Section::make('Лид')->columnSpanFull()->columns(['default' => 1, 'sm' => 2, 'xl' => 4])->schema([
                TextEntry::make('participant_name')->label('Имя')->placeholder('Не указано')->weight('bold'),
                TextEntry::make('participant_email')
                    ->label('Email')
                    ->placeholder('Не указан — добавьте в карточку поставщика')
                    ->copyable(fn (CrmMailThread $record): bool => $record->hasValidRecipient())
                    ->url(fn (CrmMailThread $record): ?string => $record->hasValidRecipient()
                        ? 'mailto:'.$record->participant_email
                        : null)
                    ->color(fn (CrmMailThread $record): string => $record->hasValidRecipient() ? 'primary' : 'danger'),
                TextEntry::make('counterparty.name')->label('Контрагент CRM')->placeholder('Новый контакт')
                    ->url(fn (CrmMailThread $record): ?string => $record->counterparty
                        ? CrmCounterpartyResource::getUrl('view', ['record' => $record->counterparty])
                        : null)
                    ->color('primary'),
                TextEntry::make('assignedUser.name')->label('Ответственный')->placeholder('Не назначен'),
                TextEntry::make('status')->label('Статус')->badge()
                    ->formatStateUsing(fn (string $state): string => CrmMailThread::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => static::statusColor($state)),
                TextEntry::make('priority')->label('Приоритет')->badge()
                    ->formatStateUsing(fn (string $state): string => CrmMailThread::PRIORITIES[$state] ?? $state),
                TextEntry::make('client_sales_stage')->label('Сделка клиента')->badge()
                    ->state(fn (CrmMailThread $record): ?string => static::effectiveSalesStage($record))
                    ->placeholder('Не отмечена')
                    ->formatStateUsing(fn (?string $state): string => CrmMailThread::SALES_STAGES[$state] ?? (string) $state)
                    ->color(fn (?string $state): string => static::salesStageColor($state)),
                TextEntry::make('next_follow_up_at')->label('Следующий контроль')
                    ->dateTime('d.m.Y H:i', 'Europe/Minsk')->placeholder('Не назначен')
                    ->color(fn (CrmMailThread $record): string => static::followUpColor($record)),
                TextEntry::make('mailbox.email')->label('Почтовый ящик'),
                TextEntry::make('last_message_at')->label('Последнее письмо')->dateTime('d.m.Y H:i', 'Europe/Minsk'),
                TextEntry::make('supplierOrderRequest.order.number')
                    ->label('Исходный заказ')
                    ->visible(fn (CrmMailThread $record): bool => $record->supplier_order_request_id !== null)
                    ->url(fn (CrmMailThread $record): string => OrderResource::getUrl('view', [
                        'record' => $record->supplierOrderRequest->order_id,
                    ]))
                    ->color('primary'),
                TextEntry::make('product.name')
                    ->label('Исходный товар')
                    ->visible(fn (CrmMailThread $record): bool => $record->product_id !== null)
                    ->url(fn (CrmMailThread $record): string => ProductResource::getUrl('view', [
                        'record' => $record->product_id,
                    ]))
                    ->color('primary'),
                TextEntry::make('manager_note')->label('Внутренняя заметка')->placeholder('Не заполнена')->columnSpanFull(),
                TextEntry::make('follow_up_note')->label('Что напомнить')->placeholder('Не заполнено')->columnSpanFull(),
                TextEntry::make('client_history')
                    ->label('История клиента')
                    ->state(fn (CrmMailThread $record): string => app(CrmMailClientContext::class)->historySummary($record))
                    ->helperText('Учитываются все темы писем этого контрагента или email.'),
                TextEntry::make('previous_client_thread')
                    ->label('Предыдущая переписка')
                    ->state(fn (CrmMailThread $record): ?string => app(CrmMailClientContext::class)->previousThread($record)?->subject)
                    ->placeholder('Других тем не найдено')
                    ->url(fn (CrmMailThread $record): ?string => ($previous = app(CrmMailClientContext::class)->previousThread($record))
                        ? static::getUrl('view', ['record' => $previous])
                        : null)
                    ->color('primary'),
                TextEntry::make('linked_quote')
                    ->label('КП этой переписки')
                    ->state(fn (CrmMailThread $record): ?string => static::linkedQuote($record)?->reference(true))
                    ->placeholder('В этой переписке КП ещё не сохранено')
                    ->url(fn (CrmMailThread $record): ?string => ($quote = static::linkedQuote($record))
                        ? CommercialDocumentResource::getUrl('view', ['record' => $quote])
                        : null)
                    ->color('primary'),
                TextEntry::make('linked_quote_result')
                    ->label('Итог контакта по КП')
                    ->state(fn (CrmMailThread $record): ?string => ($quote = static::linkedQuote($record))
                        ? (CommercialDocument::CONTACT_RESULTS[$quote->last_contact_result] ?? null)
                        : null)
                    ->placeholder('Не зафиксирован'),
            ]),
            Section::make('Счета, КП и договоры этой переписки')
                ->icon('heroicon-o-document-text')->columnSpanFull()->compact()
                ->schema([
                    RepeatableEntry::make('thread_documents')->hiddenLabel()
                        ->state(fn (CrmMailThread $record) => app(MailQuoteHandoff::class)->linkedDocuments($record)->load('contracts.creator'))
                        ->schema([
                            TextEntry::make('number')->label('Документ')->url(fn (CommercialDocument $record) => CommercialDocumentResource::getUrl('view', ['record' => $record])),
                            TextEntry::make('type')->label('Вид')->formatStateUsing(fn ($state) => CommercialDocument::TYPES[$state] ?? $state),
                            TextEntry::make('status')->label('Статус')->formatStateUsing(fn ($state) => CommercialDocument::STATUSES[$state] ?? $state),
                            ViewEntry::make('document_contracts')
                                ->hiddenLabel()
                                ->visible(fn (CommercialDocument $record): bool => $record->contracts->isNotEmpty())
                                ->view('filament.crm-mail.document-contracts', fn (CommercialDocument $record): array => [
                                    'contracts' => $record->contracts,
                                ])->columnSpanFull(),
                        ])->columns(3),
                ]),
            Section::make('История работы с письмом')
                ->columnSpanFull()->collapsible()->collapsed()
                ->visible(fn (): bool => auth()->user()?->isAdmin() === true)
                ->schema([
                    ViewEntry::make('work_history')->hiddenLabel()
                        ->view('filament.crm-mail.work-history'),
                ]),
            Section::make('Переписка')
                ->extraAttributes(['class' => 'crm-mail-conversation'])
                ->description('Входящие и ответы сотрудников собраны в одной цепочке.')
                ->columnSpanFull()
                ->schema([
                    RepeatableEntry::make('messages')->hiddenLabel()->schema([
                        ViewEntry::make('mail_preview')->hiddenLabel()
                            ->view('filament.crm-mail.message-preview', function (CrmMailMessage $record, mixed $livewire): array {
                                $preview = app(CrmMailMessagePreview::class);

                                return [
                                    'message' => $record,
                                    'safeHtml' => $preview->compactHtml($record),
                                    'hasVisibleBody' => $preview->hasVisibleContent($record),
                                    'originalHtml' => $preview->originalHtml($record),
                                    'wasUnread' => $livewire instanceof ViewCrmMailThread
                                        && in_array((int) $record->id, $livewire->initiallyUnreadMessageIds, true),
                                    'readers' => auth()->user()?->isAdmin() ? $record->readers : collect(),
                                    'isLatestMessage' => $livewire instanceof ViewCrmMailThread
                                        && (int) $livewire->getRecord()->messages->first()?->id === (int) $record->id,
                                    'canTakeThread' => $livewire instanceof ViewCrmMailThread
                                        && $livewire->canTakeThread(),
                                    'canMarkPotentialDeal' => $livewire instanceof ViewCrmMailThread
                                        && $livewire->canMarkPotentialDeal(),
                                    'canSkipThread' => $livewire instanceof ViewCrmMailThread
                                        && $livewire->canSkipThread(),
                                ];
                            })
                            ->columnSpanFull(),
                    ]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->stackedOnMobile()
            ->poll('60s')
            ->searchable()
            ->searchPlaceholder('Email, отправитель, тема, текст, № заказа или КП')
            ->searchDebounce('650ms')
            ->searchUsing(fn (Builder $query, string $search): Builder => static::searchMail($query, $search))
            ->recordClasses(fn (CrmMailThread $record): string => static::mailRowClasses($record))
            ->columns([
                TextColumn::make('last_message_at')
                    ->label('Дата')
                    ->dateTime('d.m.Y H:i', 'Europe/Minsk')
                    ->description(fn (CrmMailThread $record): string => static::mailReadLabel($record))
                    ->icon(fn (CrmMailThread $record): string => static::mailReadIcon($record))
                    ->color(fn (CrmMailThread $record): string => static::mailReadColor($record))
                    ->weight(fn (CrmMailThread $record): string => static::unreadCount($record) > 0 ? 'bold' : 'medium')
                    ->width('8.5rem')
                    ->grow(false)
                    ->sortable(),
                TextColumn::make('participant_name')
                    ->extraCellAttributes(['class' => 'crm-mail-sender-cell'])
                    ->label('Отправитель')
                    ->weight(fn (CrmMailThread $record): string => static::unreadCount($record) > 0 ? 'bold' : 'medium')
                    ->limit(30)
                    ->tooltip(fn (CrmMailThread $record): ?string => $record->participant_name)
                    ->description(fn (CrmMailThread $record): string => $record->participant_email)
                    ->width('11.5rem')
                    ->grow(false),
                TextColumn::make('subject')->label('Последняя тема')->limit(80)->wrap()
                    ->extraCellAttributes(['class' => 'crm-mail-subject-cell'])
                    ->weight(fn (CrmMailThread $record): string => static::unreadCount($record) > 0 ? 'bold' : 'medium')
                    ->description(fn (CrmMailThread $record): HtmlString => new HtmlString(
                        (static::unreadCount($record) > 0
                            ? '<span class="crm-mail-unread-label">Не прочитано · '.static::unreadCount($record).'</span> · '
                            : '').(int) $record->messages_count.' писем'
                    ))
                    ->icon(fn (CrmMailThread $record): ?string => filled($record->manager_note)
                        ? 'heroicon-o-document-text'
                        : null)
                    ->iconColor('warning')
                    ->tooltip(fn (CrmMailThread $record): ?string => $record->manager_note ?: $record->subject)
                    ->width('18rem')
                    ->grow(),
                TextColumn::make('counterparty.name')->label('CRM')->placeholder('Новый лид')
                    ->extraCellAttributes(['class' => 'crm-mail-client-cell'])
                    ->description(fn (CrmMailThread $record): ?string => $record->contact?->full_name)
                    ->url(fn (CrmMailThread $record): ?string => $record->counterparty
                        ? CrmCounterpartyResource::getUrl('view', ['record' => $record->counterparty])
                        : null)
                    ->color('primary')
                    ->limit(26)
                    ->width('8.5rem')
                    ->grow(false),
                TextColumn::make('assignedUser.name')->label('Ответственный')->default('Не назначен')
                    ->extraCellAttributes(['class' => 'crm-mail-owner-cell'])
                    ->action(fn (CrmMailThread $record, ListCrmMailThreads $livewire) => $livewire->mountAction(
                        'assign_responsible', [], context: ['table' => true, 'recordKey' => (string) $record->getKey()],
                    ))
                    ->disabled(fn (CrmMailThread $record): bool => $record->trashed() || in_array($record->status, ['draft', 'closed', 'spam'], true))
                    ->color(fn (CrmMailThread $record, ListCrmMailThreads $livewire): string => $livewire->activeTab === 'needs_response' && $record->assigned_user_id === null ? 'danger' : 'gray')
                    ->weight(fn (CrmMailThread $record, ListCrmMailThreads $livewire): string => $livewire->activeTab === 'needs_response' && $record->assigned_user_id === null ? 'bold' : 'medium')
                    ->icon(fn (CrmMailThread $record, ListCrmMailThreads $livewire): ?string => $livewire->activeTab === 'needs_response' && $record->assigned_user_id === null ? 'heroicon-o-exclamation-circle' : null)
                    ->description(function (CrmMailThread $record, ListCrmMailThreads $livewire): ?HtmlString {
                        if ($livewire->activeTab !== 'needs_response' || $record->replyWaitingMinutes() === null) {
                            return null;
                        }
                        $color = match (true) {
                            $record->replyWaitingMinutes() >= 1440 => '#ef4444',
                            $record->replyWaitingMinutes() >= 120 => '#d97706',
                            default => '#9ca3af',
                        };

                        $lastIncoming = $livewire->showsClientsAwaitingReply() && $record->client_last_incoming_at
                            ? '<span style="white-space:nowrap">Вход. '.e($record->client_last_incoming_at->timezone('Europe/Minsk')->format('d.m H:i')).'</span><br>'
                            : '';

                        if ($livewire->showsClientsAwaitingReply() && $record->reply_delivery_failed_at) {
                            $lastIncoming .= '<span style="white-space:nowrap;color:#dc2626">Проверить доставку '
                                .e($record->reply_delivery_failed_at->timezone('Europe/Minsk')->format('d.m H:i')).'</span><br>';
                        }
                        if ($livewire->showsClientsAwaitingReply() && $record->reply_unconfirmed_at) {
                            $lastIncoming .= '<span style="white-space:nowrap;color:#d97706">Проверить: исходящее без адресатов '
                                .e($record->reply_unconfirmed_at->timezone('Europe/Minsk')->format('d.m H:i')).'</span><br>';
                        }

                        return new HtmlString($lastIncoming.'<span style="white-space:nowrap;font-weight:600;color:'.$color.'">'.e($record->replyWaitingLabel()).'</span>');
                    })
                    ->tooltip(fn (CrmMailThread $record): string => ($record->assignedUser?->name ?: 'Ответственный не назначен')
                        .(! $record->trashed() && ! in_array($record->status, ['draft', 'closed', 'spam'], true) ? ' · Нажмите, чтобы назначить менеджера' : '')
                        .($record->reply_waiting_since ? ' · Без ответа с '.$record->reply_waiting_since->timezone('Europe/Minsk')->format('d.m.Y H:i') : ''))
                    ->limit(24)
                    ->width('7.5rem')
                    ->grow(false)
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query
                        ->orderByRaw('CASE WHEN crm_mail_threads.assigned_user_id IS NULL THEN 1 ELSE 0 END')
                        ->orderBy(User::query()->select('name')->whereColumn('users.id', 'crm_mail_threads.assigned_user_id'), $direction)),
                TextColumn::make('priority')->label('Приоритет')->badge()
                    ->extraCellAttributes(['class' => 'crm-mail-priority-cell'])
                    ->formatStateUsing(fn (string $state): string => CrmMailThread::PRIORITIES[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'urgent' => 'danger', 'high' => 'warning', 'low' => 'gray', default => 'info',
                    })
                    ->width('5.5rem')
                    ->grow(false),
                TextColumn::make('status')->label('Состояние')->badge()->sortable()
                    ->extraCellAttributes(['class' => 'crm-mail-status-cell'])
                    ->formatStateUsing(fn (string $state): string => CrmMailThread::STATUSES[$state] ?? $state)
                    ->description(fn (CrmMailThread $record, ListCrmMailThreads $livewire): ?string => match (true) {
                        $record->hasDueFollowUp() => 'Пора связаться · '.$record->next_follow_up_at->timezone('Europe/Minsk')->format('d.m H:i'),
                        $livewire->showsClientsAwaitingReply() && $record->next_follow_up_at !== null => 'Срок · '.$record->next_follow_up_at->timezone('Europe/Minsk')->format('d.m H:i'),
                        default => null,
                    })
                    ->color(fn (string $state): string => static::statusColor($state))
                    ->width('6.5rem')
                    ->grow(false),
                TextColumn::make('client_sales_stage')->label('Сделка')->badge()
                    ->extraCellAttributes(['class' => 'crm-mail-stage-cell'])
                    ->state(fn (CrmMailThread $record): ?string => static::effectiveSalesStage($record))
                    ->placeholder('—')
                    ->formatStateUsing(fn (?string $state): string => CrmMailThread::SALES_STAGES[$state] ?? (string) $state)
                    ->color(fn (?string $state): string => static::salesStageColor($state))
                    ->icon(fn (CrmMailThread $record): ?string => static::commercialOfferIcon($record))
                    ->iconColor(fn (CrmMailThread $record): string => static::commercialOfferIconColor($record))
                    ->tooltip(fn (CrmMailThread $record): ?string => static::commercialOfferTooltip($record))
                    ->width('6.5rem')
                    ->grow(false),
            ])
            ->defaultSort(function (Builder $query, ListCrmMailThreads $livewire): Builder {
                if ($livewire->showsClientsAwaitingReply() && blank($livewire->getTableSortColumn())) {
                    // An explicit deadline (overdue first, then the nearest) goes first, the rest by how long the customer waits.
                    return $query
                        ->orderByRaw('CASE WHEN crm_mail_threads.next_follow_up_at IS NULL THEN 1 ELSE 0 END')
                        ->orderBy('crm_mail_threads.next_follow_up_at')
                        ->orderBy('reply_waiting_since')
                        ->orderBy('crm_mail_threads.id');
                }

                if ($livewire->activeTab === 'needs_response' && blank($livewire->getTableSortColumn())) {
                    return $query
                        ->orderBy('reply_waiting_since')
                        ->orderBy('crm_mail_threads.id');
                }

                return $query->orderByDesc('last_message_at')->orderByDesc('crm_mail_threads.id');
            }, 'desc')
            ->filters([
                SelectFilter::make('assigned_user_id')
                    ->label('Ответственный')
                    ->placeholder('Все ответственные')
                    ->options(fn (): array => ['mine' => 'Мои переписки', 'unassigned' => 'Без ответственного']
                        + User::query()
                            ->where(fn (Builder $staff): Builder => $staff->crmStaff()
                                ->orWhereIn('id', CrmMailThread::query()->withTrashed()->visibleTo(auth()->user())
                                    ->whereNotNull('assigned_user_id')->select('assigned_user_id')))
                            ->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'mine' => $query->where('assigned_user_id', auth()->id()),
                        'unassigned' => $query->whereNull('assigned_user_id'),
                        null, '' => $query,
                        default => $query->where('assigned_user_id', (int) $data['value']),
                    })
                    ->searchable()
                    ->preload(),
                SelectFilter::make('reaction')->label('Причина реакции')->placeholder('Все причины')
                    ->options([
                        'new' => 'Новая переписка',
                        'waiting_manager' => 'Нужен ответ',
                        'follow_up' => 'Пора связаться',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'new', 'waiting_manager' => $query->where('status', $data['value']),
                        'follow_up' => $query->followUpDue(),
                        default => $query,
                    }),
                SelectFilter::make('status')->label('Статус')->options(CrmMailThread::STATUSES),
                SelectFilter::make('priority')->label('Приоритет')->options(CrmMailThread::PRIORITIES),
                SelectFilter::make('sales_stage')->label('Стадия переписки')->options(CrmMailThread::SALES_STAGES),
                SelectFilter::make('product_id')->label('Товар')
                    ->relationship('product', 'name')
                    ->searchable(['name', 'sku']),
            ], layout: FiltersLayout::AboveContentCollapsible)
            ->filtersFormColumns(['md' => 3, '2xl' => 6])
            ->deferFilters(false)
            ->emptyStateHeading(fn (ListCrmMailThreads $livewire): string => filled($livewire->getTableSearch())
                ? 'По запросу ничего не найдено'
                : ($livewire->showsClientsAwaitingReply() ? 'Все клиенты за сегодня и вчера получили ответ'
                    : ($livewire->activeTab === 'needs_response' ? 'Нет переписок, требующих реакции' : 'Переписок нет')))
            ->emptyStateDescription('Проверьте выбранный ящик, папку и фильтры.')
            ->emptyStateActions([
                Action::make('search_all_mail')->label('Искать во всех письмах')->icon('heroicon-o-magnifying-glass')
                    ->visible(fn (ListCrmMailThreads $livewire): bool => $livewire->activeTab !== 'all' && filled($livewire->getTableSearch()))
                    ->action(fn (ListCrmMailThreads $livewire) => $livewire->selectMailTab('all')),
            ])
            ->recordActions([
                ViewAction::make()->label('Открыть')
                    ->iconButton()
                    ->tooltip('Открыть письмо')
                    ->visible(fn (CrmMailThread $record): bool => ! $record->trashed()),
                Action::make('open_client_history')
                    ->label('Вся цепочка клиента')
                    ->icon('heroicon-o-clock')
                    ->iconButton()
                    ->tooltip('Все письма, звонки, КП, заказы и действия по клиенту')
                    ->color('primary')
                    ->visible(fn (CrmMailThread $record): bool => $record->counterparty !== null)
                    ->url(fn (CrmMailThread $record): string => CrmCounterpartyResource::getUrl('view', [
                        'record' => $record->counterparty,
                    ])),
                Action::make('open_quote')
                    ->label('Открыть КП')
                    ->icon('heroicon-o-document-currency-dollar')
                    ->iconButton()
                    ->tooltip('Открыть связанное коммерческое предложение')
                    ->color('info')
                    ->visible(fn (CrmMailThread $record): bool => static::linkedQuote($record) !== null)
                    ->url(fn (CrmMailThread $record): ?string => ($quote = static::linkedQuote($record))
                        ? CommercialDocumentResource::getUrl('view', ['record' => $quote])
                        : null),
                ManageMailThreadNotesAction::make()
                    ->iconButton(),
                AssignMailThreadAction::make()
                    ->iconButton(),
                Action::make('quick_quote')
                    ->label('Быстрое КП')
                    ->icon('heroicon-o-document-currency-dollar')
                    ->iconButton()
                    ->tooltip('Создать коммерческое предложение')
                    ->color('success')
                    ->visible(fn (CrmMailThread $record): bool => ! $record->trashed() && $record->status !== 'draft')
                    ->modalHeading('Быстрое коммерческое предложение')
                    ->modalDescription('Для разбора используются тема, текст письма и PDF-вложения. Сканированные PDF распознаются ИИ. Компания и товары будут предложены автоматически, а цены всегда берутся только из нашей базы.')
                    ->modalSubmitActionLabel('Продолжить к КП')
                    ->modalWidth('7xl')
                    ->fillForm(function (CrmMailThread $record): array {
                        $prepared = app(QuickCommercialOfferService::class)->prepare($record);

                        return array_merge($prepared['prefill'], [
                            'product_ids' => $prepared['default_product_ids'],
                            'analysis_summary' => $prepared['analysis_summary'],
                            'unmatched_items_summary' => static::unmatchedItemsSummary($prepared['unmatched_items']),
                            'save_client_to_crm' => true,
                        ]);
                    })
                    ->schema([
                        Section::make('Клиент')
                            ->compact()
                            ->columns(2)
                            ->schema([
                                TextInput::make('client_company')->label('Компания')->required()->maxLength(255),
                                TextInput::make('client_name')->label('Контактное лицо')->maxLength(255),
                                TextInput::make('client_email')->label('Email')->email()->required()->maxLength(255),
                                TextInput::make('client_phone')->label('Телефон')->maxLength(80),
                                TextInput::make('client_unp')->label('УНП')->length(9),
                                TextInput::make('client_address')->label('Юридический адрес')->maxLength(500),
                                Toggle::make('save_client_to_crm')->label('Сохранить клиента в CRM')
                                    ->helperText('Сохраняются только проверенные поля.')
                                    ->columnSpanFull(),
                            ]),
                        Section::make('Автоматический разбор письма')
                            ->compact()
                            ->collapsible()
                            ->collapsed()
                            ->schema([
                                Textarea::make('analysis_summary')->label('Что распознано')
                                    ->disabled()->dehydrated(false)->rows(2),
                                Textarea::make('unmatched_items_summary')->label('Не найдено в каталоге')
                                    ->disabled()->dehydrated(false)->rows(2),
                            ]),
                        Section::make('Подбор товара')
                            ->compact()
                            ->schema([
                                ...static::manualProductSearchFields(),
                                Toggle::make('create_missing_products')->label('Создать черновик, если товара нет')->live()
                                    ->helperText('Черновик не появится на сайте до проверки.'),
                                Select::make('draft_category_id')->label('Категория нового черновика')
                                    ->options(fn (): array => Category::query()->orderBy('name')->pluck('name', 'id')->all())
                                    ->searchable()->visible(fn (Get $get): bool => (bool) $get('create_missing_products'))
                                    ->required(fn (Get $get): bool => (bool) $get('create_missing_products')),
                                Select::make('product_ids')
                                    ->label('Товары для КП')
                                    ->multiple()->required(fn (Get $get): bool => ! (bool) $get('create_missing_products'))->searchable()
                                    ->options(function (CrmMailThread $record, Get $get): array {
                                        $service = app(QuickCommercialOfferService::class);

                                        return $service->productLabels((array) $get('manual_suggestion_ids'))
                                            + $service->prepare($record)['suggestions'];
                                    })
                                    ->getSearchResultsUsing(fn (string $search): array => app(QuickCommercialOfferService::class)->catalogSearchProducts($search))
                                    ->getOptionLabelsUsing(fn (array $values): array => app(QuickCommercialOfferService::class)->productLabels($values))
                                    ->helperText('Найденные варианты показаны выше. Можно найти любой товар каталога.'),
                            ]),
                    ])
                    ->action(function (CrmMailThread $record, array $data) {
                        $prepared = app(QuickCommercialOfferService::class)->prepare($record);
                        $saver = app(QuickCommercialOfferSaver::class);
                        if ($data['save_client_to_crm'] ?? false) {
                            $saver->saveClient($record, $data, $prepared['analysis']);
                        }
                        $missingItems = static::quickOfferMissingItems($prepared, $data);
                        $newProducts = ($data['create_missing_products'] ?? false)
                            ? $saver->createDraftProducts($missingItems, (int) $data['draft_category_id'])
                            : [];
                        session()->put('commercial_document_prefill', array_merge($prepared['prefill'], [
                            'client_company' => $data['client_company'],
                            'client_name' => $data['client_name'] ?? null,
                            'client_email' => $data['client_email'],
                            'client_phone' => $data['client_phone'] ?? null,
                            'client_unp' => $data['client_unp'] ?? null,
                            'client_address' => $data['client_address'] ?? null,
                        ]));
                        session()->put('commercial_document_product_ids', array_values(array_unique(array_merge($data['product_ids'] ?? [], array_keys($newProducts)))));
                        session()->put('commercial_document_product_quantities', $prepared['product_quantities'] + $newProducts);
                        session()->put('commercial_document_create_mail_draft', true);

                        return redirect(CommercialDocumentResource::getUrl('create'));
                    }),
                MailRowActions::make([
                    OfficeAssistantActions::start(),
                    OfficeAssistantActions::review(),
                    Action::make('edit_draft')
                        ->label('Редактировать черновик')
                        ->icon('heroicon-o-pencil-square')
                        ->color('warning')
                        ->visible(fn (CrmMailThread $record): bool => ! $record->trashed() && $record->status === 'draft')
                        ->fillForm(fn (CrmMailThread $record): array => static::draftData($record))
                        ->schema(static::draftFields(false))
                        ->modalWidth('6xl')
                        ->action(function (CrmMailThread $record, array $data): void {
                            app(SupplierRequestMailDraftService::class)->update(
                                $record,
                                static::mergeRecipients($data, 'recipients', 'address_book_to'),
                                $data['subject'],
                                $data['body'],
                                auth()->user(),
                                static::mergeRecipients($data, 'cc', 'address_book_cc'),
                                $data['attachments'] ?? [],
                                $data['attachment_file_names'] ?? [],
                            );
                            Notification::make()->success()->title('Черновик сохранён')->send();
                        }),
                    Action::make('send_draft')
                        ->label('Отправить письмо')
                        ->icon('heroicon-o-paper-airplane')
                        ->color('success')
                        ->visible(fn (CrmMailThread $record): bool => ! $record->trashed() && $record->status === 'draft')
                        ->disabled(fn (CrmMailThread $record): bool => ! $record->hasValidRecipient())
                        ->tooltip(fn (CrmMailThread $record): ?string => $record->hasValidRecipient()
                            ? null
                            : 'Сначала укажите хотя бы одного получателя')
                        ->fillForm(fn (CrmMailThread $record): array => static::draftData($record))
                        ->schema(static::draftFields(true))
                        ->modalWidth('6xl')
                        ->modalSubmitActionLabel('Отправить письмо')
                        ->modalHeading('Отправить письмо')
                        ->action(function (CrmMailThread $record, array $data): void {
                            try {
                                $thread = app(SupplierRequestMailDraftService::class)->update(
                                    $record,
                                    static::mergeRecipients($data, 'recipients', 'address_book_to'),
                                    $data['subject'],
                                    $data['body'],
                                    auth()->user(),
                                    static::mergeRecipients($data, 'cc', 'address_book_cc'),
                                    $data['attachments'] ?? [],
                                    $data['attachment_file_names'] ?? [],
                                );
                                app(CrmMailSender::class)->sendDraft($thread, auth()->user());
                                Notification::make()->success()->title('Письмо отправлено')->send();
                            } catch (Throwable $exception) {
                                Notification::make()->danger()->title('Письмо не отправлено')->body($exception->getMessage())->send();
                            }
                        }),
                    Action::make('add_supplier_email')
                        ->label('Добавить email в карточку')
                        ->icon('heroicon-o-at-symbol')
                        ->color('danger')
                        ->visible(fn (CrmMailThread $record): bool => ! $record->trashed()
                            && $record->status === 'draft'
                            && $record->supplier_order_request_id !== null
                            && ! $record->hasValidRecipient()
                            && static::supplierEmailCardUrl($record) !== null)
                        ->url(fn (CrmMailThread $record): ?string => static::supplierEmailCardUrl($record))
                        ->openUrlInNewTab(),
                    Action::make('take')
                        ->label('Взять в работу')->icon('heroicon-o-hand-raised')->color('warning')
                        ->visible(fn (CrmMailThread $record): bool => ! $record->trashed()
                            && $record->status !== 'draft'
                            && ($record->assigned_user_id !== auth()->id() || $record->status === 'new'))
                        ->action(fn (CrmMailThread $record) => $record->takeFor((int) auth()->id(), recordClaim: true)),
                    Action::make('mark_potential_deal')
                        ->label('В потенциальные сделки')
                        ->icon('heroicon-o-currency-dollar')
                        ->color('info')
                        ->visible(fn (CrmMailThread $record): bool => ! $record->trashed()
                            && ! in_array($record->status, ['draft', 'spam'], true)
                            && blank($record->sales_stage))
                        ->action(fn (CrmMailThread $record) => $record->update([
                            'sales_stage' => 'new_inquiry',
                            'assigned_user_id' => $record->assigned_user_id ?: auth()->id(),
                            'next_follow_up_at' => now()->addWeekday()->setTime(10, 0),
                            'follow_up_note' => 'Уточнить потребность клиента и следующий шаг.',
                        ])),
                    Action::make('manage_deal')
                        ->label('Стадия и контроль')
                        ->icon('heroicon-o-calendar-days')
                        ->color('warning')
                        ->visible(fn (CrmMailThread $record): bool => ! $record->trashed() && filled($record->sales_stage))
                        ->fillForm(fn (CrmMailThread $record): array => [
                            'sales_stage' => $record->sales_stage,
                            'next_follow_up_at' => $record->next_follow_up_at,
                            'follow_up_note' => $record->follow_up_note,
                        ])
                        ->schema([
                            Select::make('sales_stage')->label('Стадия сделки')
                                ->options(CrmMailThread::SALES_STAGES)->required(),
                            DateTimePicker::make('next_follow_up_at')->label('Дата и время контроля')
                                ->seconds(false)->native(false),
                            Textarea::make('follow_up_note')->label('Что сделать')
                                ->rows(3)->maxLength(3000),
                        ])
                        ->action(function (CrmMailThread $record, array $data): void {
                            $finished = in_array($data['sales_stage'], ['won', 'lost'], true);
                            $record->update([
                                'sales_stage' => $data['sales_stage'],
                                'next_follow_up_at' => $finished ? null : ($data['next_follow_up_at'] ?? null),
                                'follow_up_note' => $data['follow_up_note'] ?? null,
                                'status' => $finished ? 'closed' : $record->status,
                                'handled_at' => $finished ? now() : $record->handled_at,
                            ]);
                        }),
                    Action::make('close')
                        ->label('Закрыть')->icon('heroicon-o-check-circle')->color('success')
                        ->visible(fn (CrmMailThread $record): bool => ! $record->trashed()
                            && ! in_array($record->status, ['draft', 'closed'], true))
                        ->action(fn (CrmMailThread $record) => $record->update(['status' => 'closed', 'handled_at' => now()])),
                    Action::make('mark_spam')
                        ->label('В спам')
                        ->icon('heroicon-o-no-symbol')
                        ->color('danger')
                        ->visible(fn (CrmMailThread $record): bool => ! $record->trashed()
                            && ! in_array($record->status, ['draft', 'spam'], true))
                        ->requiresConfirmation()
                        ->modalHeading('Отправить в спам и заблокировать адрес?')
                        ->modalDescription('Переписка исчезнет из рабочей почты. Следующие письма с этого адреса автоматически попадут в «Спам» без уведомлений и счётчика непрочитанных.')
                        ->action(fn (CrmMailThread $record) => $record->markAsSpam()),
                    Action::make('restore_spam')
                        ->label('Вернуть и разблокировать')
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->color('success')
                        ->visible(fn (CrmMailThread $record): bool => ! $record->trashed() && $record->status === 'spam')
                        ->action(fn (CrmMailThread $record) => $record->restoreFromSpam()),
                    EditAction::make()
                        ->visible(fn (CrmMailThread $record): bool => ! $record->trashed() && $record->status !== 'draft'),
                    Action::make('trash')
                        ->label('В корзину')
                        ->icon('heroicon-o-trash')
                        ->color('danger')
                        ->visible(fn (CrmMailThread $record): bool => ! $record->trashed())
                        ->requiresConfirmation()
                        ->modalHeading('Переместить переписку в корзину?')
                        ->modalDescription('Переписку можно будет восстановить. Новое письмо клиента также автоматически вернёт её в работу.')
                        ->action(fn (CrmMailThread $record) => $record->delete()),
                    Action::make('restore')
                        ->label('Восстановить')
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->color('success')
                        ->visible(fn (CrmMailThread $record): bool => $record->trashed())
                        ->action(fn (CrmMailThread $record) => $record->restore()),
                    Action::make('delete_forever')
                        ->label('Удалить навсегда')
                        ->icon('heroicon-o-x-circle')
                        ->color('danger')
                        ->visible(fn (CrmMailThread $record): bool => $record->trashed() && auth()->user()?->isAdmin() === true)
                        ->requiresConfirmation()
                        ->modalHeading('Удалить переписку навсегда?')
                        ->modalDescription('Будут окончательно удалены вся цепочка и сохранённые письма. Это действие нельзя отменить.')
                        ->action(fn (CrmMailThread $record) => $record->forceDelete()),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('mark_spam_selected')
                        ->label('Отметить выбранное как спам')
                        ->icon('heroicon-o-no-symbol')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalHeading('Отметить выбранные письма как спам?')
                        ->modalDescription('Отправители будут заблокированы, а новые письма от них будут сразу попадать в «Спам» без уведомлений.')
                        ->action(function (Collection $records): void {
                            $active = $records->filter(fn (CrmMailThread $record): bool => ! $record->trashed()
                                && $record->status !== 'draft');
                            $active->each(fn (CrmMailThread $record) => $record->markAsSpam());

                            Notification::make()
                                ->success()
                                ->title('Письма отмечены как спам')
                                ->body('Обработано переписок: '.$active->count())
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('trash_selected')
                        ->label('Удалить выбранные')
                        ->icon('heroicon-o-trash')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalHeading('Переместить выбранные переписки в корзину?')
                        ->modalDescription('Их можно будет восстановить во вкладке «Корзина».')
                        ->action(function (Collection $records): void {
                            $active = $records->reject(fn (CrmMailThread $record): bool => $record->trashed());
                            $active->each(fn (CrmMailThread $record) => $record->delete());

                            Notification::make()
                                ->success()
                                ->title('Письма перемещены в корзину')
                                ->body('Удалено переписок: '.$active->count())
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('restore_selected')
                        ->label('Восстановить выбранные')
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->color('success')
                        ->requiresConfirmation()
                        ->action(function (Collection $records): void {
                            $trashed = $records->filter(fn (CrmMailThread $record): bool => $record->trashed());
                            $trashed->each(fn (CrmMailThread $record) => $record->restore());

                            Notification::make()
                                ->success()
                                ->title('Письма восстановлены')
                                ->body('Восстановлено переписок: '.$trashed->count())
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('delete_forever_selected')
                        ->label('Удалить выбранные навсегда')
                        ->icon('heroicon-o-x-circle')
                        ->color('danger')
                        ->visible(fn (): bool => auth()->user()?->isAdmin() === true)
                        ->requiresConfirmation()
                        ->modalHeading('Удалить выбранные переписки навсегда?')
                        ->modalDescription('Окончательно удаляются только выбранные записи, которые уже находятся в корзине.')
                        ->action(function (Collection $records): void {
                            $trashed = $records->filter(fn (CrmMailThread $record): bool => $record->trashed());
                            $count = $trashed->count();
                            $trashed->each(fn (CrmMailThread $record) => $record->forceDelete());

                            Notification::make()
                                ->success()
                                ->title('Письма удалены навсегда')
                                ->body('Удалено переписок: '.$count)
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                ]),
            ]);
    }

    private static function searchMail(Builder $query, string $search): Builder
    {
        foreach (preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $term) {
            $pattern = '%'.$term.'%';
            $query->where(fn (Builder $threads): Builder => $threads
                ->whereAny(['participant_name', 'participant_email', 'subject'], 'like', $pattern)
                ->orWhereHas('messages', fn (Builder $messages): Builder => $messages->visibleTo(auth()->user())
                    ->whereAny(['from_email', 'from_name', 'subject', 'text_body'], 'like', $pattern))
                ->orWhereHas('counterparty', fn (Builder $client): Builder => $client
                    ->whereAny(['name', 'legal_name', 'unp'], 'like', $pattern))
                ->orWhereHas('contact', fn (Builder $contact): Builder => $contact->where('full_name', 'like', $pattern))
                ->orWhereHas('order', fn (Builder $orders): Builder => $orders->where('number', 'like', $pattern))
                ->orWhereHas('supplierOrderRequest.order', fn (Builder $orders): Builder => $orders->where('number', 'like', $pattern))
                ->orWhereHas('commercialDocuments', fn (Builder $documents): Builder => $documents->where('number', 'like', $pattern)));
        }

        return $query;
    }

    public static function statusColor(string $state): string
    {
        return match ($state) {
            'draft' => 'warning',
            'new', 'waiting_manager', 'spam' => 'danger',
            'in_progress' => 'warning',
            'waiting_customer' => 'info',
            'closed' => 'success',
            default => 'gray',
        };
    }

    public static function salesStageColor(?string $stage): string
    {
        return match ($stage) {
            'new_inquiry' => 'danger',
            'qualification' => 'warning',
            'proposal_sent' => 'info',
            'contact_planned', 'decision_pending' => 'warning',
            'negotiation' => 'primary',
            'needs_revision' => 'warning',
            'won' => 'success',
            'lost' => 'gray',
            default => 'gray',
        };
    }

    public static function followUpLabel(CrmMailThread $record): ?string
    {
        if (! $record->next_follow_up_at) {
            return null;
        }

        $prefix = $record->next_follow_up_at->isPast() ? 'Просрочено' : 'Контроль';

        return $prefix.': '.$record->next_follow_up_at->timezone('Europe/Minsk')->format('d.m H:i');
    }

    public static function followUpColor(CrmMailThread $record): string
    {
        if ($record->next_follow_up_at?->isPast()) {
            return 'danger';
        }

        return 'gray';
    }

    public static function commercialOfferIcon(CrmMailThread $record): ?string
    {
        $documents = app(CrmMailClientContext::class)->commercialDocuments($record);

        if ($documents->contains(fn ($document): bool => $document->ai_assisted && $document->status === 'sent')) {
            return 'heroicon-o-sparkles';
        }

        return $documents->contains(fn ($document): bool => $document->status === 'sent')
            ? 'heroicon-o-document-check'
            : null;
    }

    public static function linkedQuote(CrmMailThread $record): ?CommercialDocument
    {
        if ($record->relationLoaded('mailListQuotes')) {
            if (! auth()->user()?->is_active || ! auth()->user()->isManager() || ! static::canView($record)) {
                return null;
            }

            return $record->getRelation('mailListQuotes')->first(
                fn (CommercialDocument $quote): bool => CommercialDocumentResource::canView($quote),
            );
        }

        return app(MailQuoteHandoff::class)->linkedQuote($record);
    }

    public static function effectiveSalesStage(CrmMailThread $record): ?string
    {
        return app(CrmMailClientContext::class)->effectiveSalesStage($record);
    }

    public static function commercialOfferIconColor(CrmMailThread $record): string
    {
        return app(CrmMailClientContext::class)->commercialDocuments($record)
            ->contains(fn ($document): bool => $document->ai_assisted && $document->status === 'sent')
            ? 'primary'
            : 'success';
    }

    public static function commercialOfferTooltip(CrmMailThread $record): ?string
    {
        $documents = app(CrmMailClientContext::class)->commercialDocuments($record);
        $isFromAnotherThread = app(CrmMailClientContext::class)->latestQuote($record)?->crm_mail_thread_id !== $record->id;
        $historySuffix = $isFromAnotherThread ? ' в другой переписке этого клиента' : '';

        if ($documents->contains(fn ($document): bool => $document->ai_assisted && $document->status === 'sent')) {
            return 'КП подготовлено с помощью ИИ и отправлено клиенту'.$historySuffix;
        }

        return $documents->contains(fn ($document): bool => $document->status === 'sent')
            ? 'Коммерческое предложение отправлено'.$historySuffix
            : null;
    }

    private static function unreadCount(CrmMailThread $record): int
    {
        return (int) ($record->personal_unread_count ?? $record->unread_count);
    }

    public static function mailReadLabel(CrmMailThread $record): string
    {
        $latest = array_key_exists('list_direction', $record->getAttributes())
            ? $record->list_direction
            : $record->latestMessage?->direction;
        $direction = match ($latest) {
            'incoming' => 'Входящее',
            'outgoing' => 'Исходящее',
            'draft' => 'Черновик',
            default => null,
        };

        if ($count = static::unreadCount($record)) {
            return $direction
                ? $direction.' · непрочитано: '.$count
                : 'Непрочитано: '.$count;
        }

        if ($direction) {
            return $direction.' · прочитано';
        }

        return match ($record->status) {
            'new' => 'Новое · прочитано',
            'closed' => 'Закрыто · прочитано',
            default => 'Прочитано',
        };
    }

    public static function mailReadIcon(CrmMailThread $record): string
    {
        if (static::unreadCount($record) > 0) {
            return 'heroicon-o-envelope';
        }

        return $record->status === 'closed'
            ? 'heroicon-o-check-circle'
            : 'heroicon-o-envelope-open';
    }

    public static function mailReadColor(CrmMailThread $record): string
    {
        if (static::unreadCount($record) > 0) {
            return 'warning';
        }

        return match ($record->status) {
            'new' => 'danger',
            'closed' => 'success',
            default => 'gray',
        };
    }

    public static function mailRowClasses(CrmMailThread $record): string
    {
        if (static::unreadCount($record) > 0) {
            return 'crm-mail-row-unread bg-warning-50 dark:bg-warning-950/40';
        }

        return match ($record->status) {
            'new' => 'bg-danger-50 dark:bg-danger-950/25',
            'closed' => 'bg-gray-100/80 opacity-70 dark:bg-gray-900/80',
            default => '',
        };
    }

    /** @return array<int, mixed> */
    public static function draftFields(bool $recipientRequired): array
    {
        return [
            Section::make('Адресаты')
                ->description('Выберите контакты CRM либо введите новые адреса вручную.')
                ->columns(2)
                ->schema([
                    static::addressBookSelect('address_book_to', 'Адресная книга — кому')
                        ->helperText('Контакты и компании из CRM.'),
                    TagsInput::make('recipients')
                        ->label('Кому')
                        ->placeholder('email@example.com')
                        ->helperText($recipientRequired
                            ? 'Нужен хотя бы один email. После ввода нажмите Enter.'
                            : 'Можно указать несколько адресов.'),
                    static::addressBookSelect('address_book_cc', 'Адресная книга — копия'),
                    TagsInput::make('cc')
                        ->label('Копия (CC)')
                        ->placeholder('copy@example.com')
                        ->helperText('Получатели копии увидят остальных адресатов.'),
                ]),
            Section::make('Письмо')
                ->schema([
                    TextInput::make('subject')->label('Тема')->required()->maxLength(255),
                    Textarea::make('body')->label('Текст письма')->rows(12)->required()->maxLength(30000),
                    FileUpload::make('attachments')
                        ->label('Вложения')
                        ->disk('local')
                        ->directory('crm-mail-attachments')
                        ->visibility('private')
                        ->multiple()
                        ->maxFiles(10)
                        ->maxSize(15360)
                        ->storeFileNamesIn('attachment_file_names')
                        ->downloadable()
                        ->openable()
                        ->helperText('До 10 файлов, каждый не более 15 МБ.'),
                ]),
        ];
    }

    /** @return array<string, mixed> */
    public static function draftData(CrmMailThread $record): array
    {
        $draft = $record->messages()->where('direction', 'draft')->first();

        return [
            'recipients' => collect($draft?->to ?? [])->pluck('email')->filter()->values()->all()
                ?: array_values(array_filter([(string) $record->participant_email])),
            'cc' => collect($draft?->cc ?? [])->pluck('email')->filter()->values()->all(),
            'subject' => (string) $record->subject,
            'body' => (string) $draft?->text_body,
            'attachments' => collect($draft?->metadata['attachments'] ?? [])->pluck('path')->filter()->values()->all(),
            'attachment_file_names' => collect($draft?->metadata['attachments'] ?? [])->pluck('name', 'path')->filter()->all(),
        ];
    }

    /** @return array<string, string> */
    public static function addressBookOptions(): array
    {
        return CrmContactPoint::query()
            ->where('type', 'email')
            ->where('is_active', true)
            ->with(['contact:id,full_name', 'counterparty:id,name'])
            ->orderByDesc('is_primary')
            ->get()
            ->mapWithKeys(function (CrmContactPoint $point): array {
                $email = mb_strtolower(trim($point->value));
                $owner = $point->contact?->full_name ?: $point->counterparty?->name ?: 'Контакт CRM';

                return filter_var($email, FILTER_VALIDATE_EMAIL)
                    ? [$email => $owner.' — '.$email]
                    : [];
            })->all();
    }

    public static function addressBookSelect(string $name, string $label): Select
    {
        return Select::make($name)
            ->label($label)
            ->options(fn (): array => static::addressBookOptions())
            ->multiple()
            ->searchable()
            ->preload()
            ->createOptionForm([
                TextInput::make('full_name')
                    ->label('Имя сотрудника')
                    ->required()
                    ->maxLength(255),
                TextInput::make('email')
                    ->label('Email')
                    ->email()
                    ->required()
                    ->maxLength(255),
                TextInput::make('position')
                    ->label('Должность / комментарий')
                    ->maxLength(255),
            ])
            ->createOptionUsing(fn (array $data): string => static::createAddressBookContact($data));
    }

    /** @param array{full_name: string, email: string, position?: string|null} $data */
    public static function createAddressBookContact(array $data): string
    {
        $email = mb_strtolower(trim($data['email']));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessages(['email' => 'Укажите корректный email.']);
        }

        $existing = CrmContactPoint::query()
            ->where('type', 'email')
            ->where('normalized_value', $email)
            ->first();
        if ($existing) {
            $existing->forceFill(['is_active' => true])->save();

            return $email;
        }

        return DB::transaction(function () use ($data, $email): string {
            $contact = CrmContact::query()->create([
                'full_name' => trim($data['full_name']),
                'position' => filled($data['position'] ?? null) ? trim((string) $data['position']) : null,
                'is_primary' => true,
                'is_active' => true,
                'notes' => 'Добавлен из адресной книги почты.',
            ]);
            CrmContactPoint::query()->create([
                'contact_id' => $contact->id,
                'type' => 'email',
                'value' => $email,
                'label' => 'рабочий',
                'is_primary' => true,
                'is_active' => true,
            ]);

            return $email;
        });
    }

    /** @return list<string> */
    public static function mergeRecipients(array $data, string $manualKey, string $bookKey): array
    {
        return collect(array_merge($data[$manualKey] ?? [], $data[$bookKey] ?? []))
            ->map(fn (mixed $email): string => mb_strtolower(trim((string) $email)))
            ->filter(fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
            ->unique()->values()->all();
    }

    public static function supplierEmailCardUrl(CrmMailThread $record): ?string
    {
        $record->loadMissing('supplierOrderRequest.supplier.crmCounterparty');
        $supplier = $record->supplierOrderRequest?->supplier;

        if ($supplier?->crmCounterparty) {
            return CrmCounterpartyResource::getUrl('edit', [
                'record' => $supplier->crmCounterparty,
            ]);
        }

        return $supplier
            ? SupplierResource::getUrl('edit', ['record' => $supplier])
            : null;
    }

    public static function unmatchedItemsSummary(array $items): string
    {
        return collect($items)->map(fn (array $item): string => trim(
            (($item['sku'] ?? null) ? $item['sku'].' — ' : '').($item['query'] ?? '').' × '.($item['quantity'] ?? 1),
        ))->filter()->implode("\n") ?: 'Все распознанные позиции найдены в каталоге.';
    }

    /** @return array<int, mixed> */
    public static function manualProductSearchFields(): array
    {
        return [
            TextInput::make('manual_product_query')
                ->label('Что нужно подобрать')
                ->placeholder('Например: Tatra KT95-N, дымоход 115 мм, бюджет до 5000 BYN')
                ->helperText('Напишите модель или название и нажмите «Найти в базе». Самый точный товар выберется автоматически.')
                ->maxLength(500)
                ->columnSpanFull(),
            Hidden::make('manual_suggestion_ids')->default([])->live(),
            SchemaActions::make([
                Action::make('match_manual_product')
                    ->label('Найти в базе')
                    ->icon('heroicon-o-magnifying-glass')
                    ->color('warning')
                    ->action(function (Get $get, Set $set): void {
                        $query = trim((string) $get('manual_product_query'));
                        if (mb_strlen($query) < 3) {
                            Notification::make()->warning()->title('Опишите, что нужно подобрать')->send();

                            return;
                        }
                        $result = app(QuickCommercialOfferService::class)->catalogSelection($query);
                        $previousSuggestionIds = array_map('intval', (array) $get('manual_suggestion_ids'));
                        $suggestionIds = array_map('intval', array_keys($result['suggestions']));
                        $recommendedId = $suggestionIds[0] ?? null;
                        $set('manual_suggestion_ids', $suggestionIds);
                        $set('manual_product_summary', static::manualProductSearchSummary($result));
                        $set('manual_product_choice', $recommendedId);

                        $manualCandidateIds = array_unique(array_merge($previousSuggestionIds, $suggestionIds));
                        $selectedIds = array_values(array_diff(
                            array_map('intval', (array) $get('product_ids')),
                            $manualCandidateIds,
                        ));
                        if ($recommendedId) {
                            $selectedIds[] = $recommendedId;
                        }
                        $set('product_ids', array_values(array_unique($selectedIds)));

                        Notification::make()
                            ->title(! $result['ready'] ? 'Нужно уточнить параметры' : ($suggestionIds === [] ? 'Точного совпадения нет' : 'Подходящие варианты найдены'))
                            ->body($result['message'])
                            ->color($suggestionIds === [] ? 'warning' : 'success')
                            ->send();
                    }),
                Action::make('research_manual_product_market')
                    ->label('Найти на рынке и поставщика')
                    ->icon('heroicon-o-globe-alt')
                    ->color('info')
                    ->slideOver()
                    ->modalWidth('7xl')
                    ->modalHeading(fn (Get $get): string => 'Поиск на рынке · '.(trim((string) $get('manual_product_query')) ?: 'товар не указан'))
                    ->modalDescription('ИИ выполнит живой поиск, проверит предложения и покажет продавцов со ссылками. Обычно это занимает до двух минут.')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Закрыть')
                    ->modalContent(fn (Get $get) => view('filament.market.live-price-research', [
                        'research' => app(MarketWebResearchService::class)->researchQuery((string) $get('manual_product_query')),
                        'pricing' => [],
                    ])),
            ])->key('quick_offer_manual_product_actions')->columnSpanFull(),
            Textarea::make('manual_product_summary')
                ->label('Результат')
                ->disabled()->dehydrated(false)->rows(2)->columnSpanFull(),
            Radio::make('manual_product_choice')
                ->label('Товар для КП')
                ->helperText('Первый, самый точный вариант уже выбран. Если нужен другой — просто нажмите на него.')
                ->options(fn (Get $get): array => app(QuickCommercialOfferService::class)
                    ->productLabels((array) $get('manual_suggestion_ids')))
                ->visible(fn (Get $get): bool => count((array) $get('manual_suggestion_ids')) > 0)
                ->live()
                ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                    $suggestionIds = array_map('intval', (array) $get('manual_suggestion_ids'));
                    $selectedIds = array_values(array_diff(
                        array_map('intval', (array) $get('product_ids')),
                        $suggestionIds,
                    ));
                    if ((int) $state > 0) {
                        $selectedIds[] = (int) $state;
                    }
                    $set('product_ids', array_values(array_unique($selectedIds)));
                })
                ->dehydrated(false)
                ->columnSpanFull(),
        ];
    }

    /** @param array{ready: bool, message: string, suggestions: array<int, string>} $result */
    public static function manualProductSearchSummary(array $result): string
    {
        if (! $result['ready']) {
            return $result['message'];
        }

        if ($result['suggestions'] === []) {
            return 'Достаточно близких совпадений в нашей базе нет. Уточните модель или выполните поиск на рынке.';
        }

        return $result['message']."\nСамый точный вариант уже выбран для КП. При необходимости нажмите другой вариант ниже.";
    }

    /** @return list<array<string, mixed>> */
    public static function quickOfferMissingItems(array $prepared, array $data): array
    {
        $items = collect((array) ($prepared['unmatched_items'] ?? []));
        $query = trim((string) ($data['manual_product_query'] ?? ''));
        $manualSuggestionIds = array_map('intval', (array) ($data['manual_suggestion_ids'] ?? []));
        $selectedIds = array_map('intval', (array) ($data['product_ids'] ?? []));

        if ($query !== '' && array_intersect($manualSuggestionIds, $selectedIds) === []) {
            $manual = app(QuickCommercialOfferService::class)->prepareText($query, false);
            $manualItems = (array) ($manual['analysis']['items'] ?? []);
            $items = $items->concat($manualItems !== [] ? $manualItems : [[
                'query' => $query,
                'sku' => null,
                'quantity' => 1,
            ]]);
        }

        return $items
            ->filter(fn ($item): bool => is_array($item) && filled($item['query'] ?? $item['sku'] ?? null))
            ->unique(fn (array $item): string => mb_strtolower(trim((string) ($item['sku'] ?? '')).'|'.trim((string) ($item['query'] ?? ''))))
            ->values()->all();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCrmMailThreads::route('/'),
            'view' => ViewCrmMailThread::route('/{record}'),
            'edit' => EditCrmMailThread::route('/{record}/edit'),
        ];
    }
}
