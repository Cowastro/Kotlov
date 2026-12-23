<?php

namespace App\Filament\Resources\CrmMailThreads\Pages;

use App\Filament\Pages\SupplierReservations;
use App\Filament\Resources\CrmMailThreads\CrmMailThreadResource;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Services\CrmMail\CrmMailClientContext;
use App\Services\CrmMail\CrmMailSender;
use App\Services\CrmMail\ImapMailboxSynchronizer;
use App\Services\CrmMail\SupplierRequestMailDraftService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;
use Throwable;

class ListCrmMailThreads extends ListRecords
{
    public const WORK_TABS = ['incoming', 'unread', 'needs_response', 'my_work', 'inbox', 'all'];

    protected static string $resource = CrmMailThreadResource::class;

    protected array $extraBodyAttributes = ['class' => 'crm-mail-list-page'];

    #[Url(as: 'mailbox', except: 'all')]
    public string $mailbox = 'all';

    /** Quick preset of «Требуют реакции»: customers waiting for an answer, last letter today or yesterday (Minsk). */
    #[Url(as: 'clients', except: '')]
    public string $clientWaiting = '';

    public function getDefaultActiveTab(): string|int|null
    {
        return 'incoming';
    }

    public function getSubheading(): ?string
    {
        return 'Очередь ответов, переписки менеджеров и почтовые папки.';
    }

    public function mount(): void
    {
        parent::mount();

        $query = CrmMailThread::query()->visibleTo(auth()->user())->followUpDue();
        if (! auth()->user()?->isAdmin()) {
            $query->where(fn (Builder $query): Builder => $query
                ->whereNull('assigned_user_id')
                ->orWhere('assigned_user_id', auth()->id()));
        }

        $dueCount = $query->count();
        if ($dueCount > 0) {
            Notification::make()
                ->warning()
                ->title('Есть просроченные напоминания по почте')
                ->body('Переписок, к которым нужно вернуться: '.$dueCount.'. Откройте вкладку «Нужен контроль».')
                ->persistent()
                ->send();
        }
    }

    public ?int $openMailMenu = null;

    protected function paginateTableQuery(Builder $query): Paginator | CursorPaginator
    {
        $page = parent::paginateTableQuery($query);
        app(CrmMailClientContext::class)->preloadListDocuments($page->getCollection());

        return $page;
    }

    private array $pageCounts = [];

    private function folderCounts(?int $mailboxId): array
    {
        if (isset($this->pageCounts[$mailboxId])) {
            return $this->pageCounts[$mailboxId];
        }

        $user = auth()->user();
        $access = CrmMailbox::query()->visibleTo($user)->orderBy('id')->pluck('id');
        $reads = DB::table('crm_mail_message_reads')->where('user_id', $user->id)->count();
        $key = 'crm-mail:folders:v2:'.hash('sha256', json_encode([
            $user->id, $user->isAdmin(), $access, $mailboxId, $reads,
        ]));

        return $this->pageCounts[$mailboxId] = Cache::remember($key, 15, fn () => static::countMessages($mailboxId, visibleOnly: true) + [
            'needs_response' => static::threadQueryForMailbox($mailboxId)->awaitingReply()->count(),
            'my_work' => static::threadQueryForMailbox($mailboxId)->assignedWork((int) $user->id)->count(),
            'potential_deals' => static::threadQueryForMailbox($mailboxId)->potentialDeals()->count(),
            'follow_up' => static::threadQueryForMailbox($mailboxId)->followUpDue()->count(),
            'clients' => static::threadQueryForMailbox($mailboxId)
                ->clientAwaitingReply(CrmMailThread::clientWaitingRecentSince())->count(),
        ]);
    }

    private array $extraCounts = [];

    private function otherMessageCounts(?int $mailboxId): array
    {
        // The folder picker renders labels only. Do not scan message history
        // for its badges unless a caller actually asks for one.
        return $this->extraCounts[$mailboxId] ??= static::messageBadgeCounts($mailboxId);
    }

    public function getTabs(): array
    {
        $mailboxId = $this->selectedMailboxId();
        $messageCounts = $this->folderCounts($mailboxId);

        $tabs = [
            'inbox' => Tab::make('Рабочая почта')
                ->icon('heroicon-o-inbox')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->whereNotIn('status', ['draft', 'spam', 'closed'])
                    ->whereHas('messages', fn (Builder $messages): Builder => $messages->where('direction', 'incoming')))
                ->badge(fn () => $this->otherMessageCounts($mailboxId)['inbox'] ?: null),
            'needs_response' => Tab::make('Требуют реакции')
                ->icon('heroicon-o-flag')
                ->modifyQueryUsing(fn (Builder $query): Builder => $this->showsClientsAwaitingReply()
                    ? $query->clientAwaitingReply(CrmMailThread::clientWaitingRecentSince())
                    : $query->awaitingReply())
                ->badge($messageCounts['needs_response'] ?: null)
                ->badgeColor('danger'),
            'my_work' => Tab::make('Мои в работе')
                ->icon('heroicon-o-briefcase')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->assignedWork((int) auth()->id()))
                ->badge($messageCounts['my_work'] ?: null)
                ->badgeColor('info'),
            'unread' => Tab::make('Непрочитанные')
                ->icon('heroicon-o-envelope')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->whereNotIn('status', ['draft', 'spam', 'closed'])
                    ->whereHas('messages', fn (Builder $messages): Builder => $messages->unreadFor(auth()->id())))
                ->badge($messageCounts['unread'] ?: null)
                ->badgeColor('warning'),
            'incoming' => Tab::make('Входящие')
                ->icon('heroicon-o-arrow-down-tray')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->whereNotIn('status', ['draft', 'spam', 'closed'])
                    ->latestMessageDirection('incoming'))
                ->badge($messageCounts['incoming'] ?: null)
                ->badgeColor('warning'),
            'potential_deals' => Tab::make('Потенциальные сделки')
                ->icon('heroicon-o-currency-dollar')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->potentialDeals())
                ->badge($messageCounts['potential_deals'] ?: null)
                ->badgeColor('info'),
            'follow_up' => Tab::make('Нужен контроль')
                ->icon('heroicon-o-bell-alert')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->followUpDue())
                ->badge($messageCounts['follow_up'] ?: null)
                ->badgeColor('danger'),
            'drafts' => Tab::make('Черновики')
                ->icon('heroicon-o-document-text')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', 'draft'))
                ->badge(fn () => $this->otherMessageCounts($mailboxId)['drafts'] ?: null)
                ->badgeColor('warning'),
            'sent' => Tab::make('Исходящие')
                ->icon('heroicon-o-paper-airplane')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->whereNotIn('status', ['draft', 'spam', 'closed'])
                    ->latestMessageDirection('outgoing'))
                ->badge(fn () => $this->otherMessageCounts($mailboxId)['sent'] ?: null)
                ->badgeColor('success'),
            'spam' => Tab::make('Спам')
                ->icon('heroicon-o-no-symbol')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', 'spam'))
                ->badge(fn () => $this->otherMessageCounts($mailboxId)['spam'] ?: null)
                ->badgeColor('danger'),
            'trash' => Tab::make('Корзина')
                ->icon('heroicon-o-trash')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->onlyTrashed())
                ->badge(fn () => $this->otherMessageCounts($mailboxId)['trash'] ?: null)
                ->badgeColor('danger'),
            'all' => Tab::make('Все письма')
                ->icon('heroicon-o-queue-list')
                ->badge(fn () => $this->otherMessageCounts($mailboxId)['all']),
        ];
        if (config('mail_intent.enabled')) {
            $tabs['meaning_review'] = Tab::make('Проверить смысл')->icon('heroicon-o-question-mark-circle')->modifyQueryUsing(fn (Builder $q): Builder => $q->whereHas('mailAssessments', fn ($a) => $a->where('category', 'unclear')->whereNull('approved_at')));
            $tabs['documents_review'] = Tab::make('Документы и возвраты')->icon('heroicon-o-document-text')->modifyQueryUsing(fn (Builder $q): Builder => $q->whereHas('mailAssessments', fn ($a) => $a->where('workstream', 'documents')->where('action_required', true)->whereNull('approved_at')));
            $tabs['purchasing'] = Tab::make('В закупки')->icon('heroicon-o-building-storefront')->modifyQueryUsing(fn (Builder $q): Builder => $q->whereHas('mailAssessments', fn ($a) => $a->where('workstream', 'purchasing')->where('action_required', true)->whereNull('approved_at')));
        }

        return $tabs;
    }

    /**
     * Badge values count individual messages while the table remains grouped
     * into threads. This prevents one long conversation from looking like one
     * new email and keeps the navigation badge tied to unread mail, not CRM
     * workflow statuses.
     *
     * @return array{inbox: int, unread: int, incoming: int, drafts: int, sent: int, spam: int, trash: int, all: int}
     */
    public static function messageBadgeCounts(?int $mailboxId = null): array
    {
        return static::countMessages($mailboxId, visibleOnly: false);
    }

    private static function countMessages(?int $mailboxId, bool $visibleOnly): array
    {
        $present = 'badge_thread.deleted_at IS NULL';
        $active = "$present AND badge_thread.status NOT IN ('draft', 'spam', 'closed')";
        $readReceipt = auth()->id() !== null ? CrmMailMessage::readReceiptQuery(auth()->id()) : null;
        $conditions = [
            'inbox' => "$active AND EXISTS (SELECT 1 FROM crm_mail_messages AS incoming_mail WHERE incoming_mail.thread_id = badge_thread.id AND incoming_mail.direction = 'incoming')",
            'unread' => "$active AND crm_mail_messages.direction = 'incoming' AND crm_mail_messages.is_read = 0"
                .($readReceipt ? ' AND NOT EXISTS ('.$readReceipt->toSql().')' : ''),
            'incoming' => "$active AND crm_mail_messages.direction = 'incoming'",
            'drafts' => "$present AND badge_thread.status = 'draft'",
            'sent' => "$active AND crm_mail_messages.direction = 'outgoing'",
            'spam' => "$present AND badge_thread.status = 'spam'",
            'trash' => 'badge_thread.deleted_at IS NOT NULL',
            'all' => $present,
        ];
        if ($visibleOnly) {
            $conditions = array_intersect_key($conditions, ['unread' => true, 'incoming' => true]);
        }

        $query = CrmMailMessage::query()->visibleTo(auth()->user())
            ->join('crm_mail_threads as badge_thread', 'badge_thread.id', '=', 'crm_mail_messages.thread_id')
            ->when($mailboxId, fn (Builder $query): Builder => $query->where('crm_mail_messages.mailbox_id', $mailboxId));
        foreach ($conditions as $key => $condition) {
            $query->selectRaw("COALESCE(SUM(CASE WHEN $condition THEN 1 ELSE 0 END), 0) AS `$key`",
                $key === 'unread' ? ($readReceipt?->getBindings() ?? []) : []);
        }
        $counts = $query->first();

        $result = [];
        foreach (array_keys($conditions) as $key) {
            $result[$key] = (int) $counts->getAttribute($key);
        }

        return $result;
    }

    protected function getTableQuery(): Builder
    {
        $query = static::threadQueryForMailbox(
            $this->selectedMailboxId(),
            CrmMailThreadResource::getEloquentQuery()->withOnly(['assignedUser', 'counterparty', 'contact'])
                ->addSelect(['list_direction' => CrmMailMessage::query()
                    ->select('direction')->whereColumn('thread_id', 'crm_mail_threads.id')
                    ->orderByDesc('id')->limit(1)]),
        );

        return match (true) {
            $this->showsClientsAwaitingReply() => $query->withClientReplyWaiting(),
            $this->activeTab === 'needs_response' => $query->withReplyWaitingSince(),
            default => $query,
        };
    }

    public function showsClientsAwaitingReply(): bool
    {
        return $this->activeTab === 'needs_response' && $this->clientWaiting === 'recent';
    }

    public function clientsAwaitingReplyCount(): int
    {
        return $this->folderCounts($this->selectedMailboxId())['clients'];
    }

    /** One click: open «Требуют реакции» with the customer preset, or switch the preset off again. */
    public function toggleClientsAwaitingReply(): void
    {
        $enable = ! $this->showsClientsAwaitingReply();
        $this->clientWaiting = $enable ? 'recent' : '';
        if ($enable && $this->activeTab !== 'needs_response') {
            $this->activeTab = 'needs_response';
            $this->updatedActiveTab();
        }
        $this->resetPage();
    }

    public static function threadQueryForMailbox(?int $mailboxId, ?Builder $query = null): Builder
    {
        return ($query ?? CrmMailThread::query()->visibleTo(auth()->user()))
            ->when($mailboxId, fn (Builder $query): Builder => $query->where('mailbox_id', $mailboxId));
    }

    public function selectedMailboxId(): ?int
    {
        if ($this->mailbox === 'all' || ! ctype_digit($this->mailbox)) {
            return null;
        }

        $mailboxId = (int) $this->mailbox;

        return CrmMailbox::query()->visibleTo(auth()->user())->whereKey($mailboxId)->where('is_enabled', true)->exists()
            ? $mailboxId
            : null;
    }

    /** @return array<int, array{id: string, email: string, name: string, unread: int}> */
    public function mailboxSwitchOptions(): array
    {
        $mailboxes = CrmMailbox::query()
            ->select(['id', 'name', 'email'])
            ->visibleTo(auth()->user())
            ->where('is_enabled', true)
            ->withCount(['messages as unread_count' => fn (Builder $query): Builder => $query
                ->unreadFor(auth()->id())
                ->whereHas('thread', fn (Builder $threads): Builder => $threads->whereNotIn('status', ['draft', 'spam', 'closed']))])
            ->orderByRaw("CASE WHEN email = 'info@kotlov.by' THEN 0 WHEN email = 'order@kotlov.by' THEN 1 ELSE 2 END")
            ->orderBy('email')
            ->get();

        return $mailboxes->map(fn (CrmMailbox $mailbox): array => [
            'id' => (string) $mailbox->id,
            'email' => $mailbox->email,
            'name' => $mailbox->email === 'info@kotlov.by'
                ? 'Основная почта'
                : ($mailbox->email === 'order@kotlov.by' ? 'Заказы и резервы' : $mailbox->name),
            'unread' => (int) $mailbox->unread_count,
        ])->all();
    }

    public function selectMailbox(string $mailbox): void
    {
        $this->mailbox = $mailbox;
        unset($this->cachedTabs);
        $this->resetPage();
    }

    public function selectMailTab(string $tab): void
    {
        if (! isset($this->getCachedTabs()[$tab])) {
            return;
        }

        $this->activeTab = $tab;
        $this->clientWaiting = '';
        $this->updatedActiveTab();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.resources.crm-mail-threads.mailbox-switcher')
                ->viewData(fn (): array => ['mailboxes' => $this->mailboxSwitchOptions()]),
            View::make('filament.resources.crm-mail-threads.work-queue')
                ->viewData(fn (): array => ['tabs' => $this->getCachedTabs(), 'workTabs' => self::WORK_TABS]),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
            EmbeddedTable::make(),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('reservationDesk')->label('Реестр резервов')->icon('heroicon-o-archive-box')
                ->url(fn (): string => SupplierReservations::getUrl())
                ->visible(fn (): bool => SupplierReservations::canAccess()
                    && $this->mailbox !== 'all' && CrmMailbox::query()->whereKey((int) $this->mailbox)->where('email', 'order@kotlov.by')->exists()),
            Action::make('sync_mail')
                ->label('Проверить почту')
                ->icon('heroicon-o-arrow-path')
                ->action(function (): void {
                    $imported = 0;
                    $skipped = 0;
                    $errors = [];

                    foreach (CrmMailbox::query()->visibleTo(auth()->user())
                        ->where('is_enabled', true)->when($this->selectedMailboxId(), fn (Builder $query, int $id): Builder => $query->whereKey($id))
                        ->get() as $mailbox) {
                        try {
                            $result = app(ImapMailboxSynchronizer::class)->sync($mailbox);
                            $imported += $result['imported'];
                            $skipped += $result['skipped'];
                        } catch (Throwable) {
                            $errors[] = $mailbox->email;
                        }
                    }

                    if ($errors !== []) {
                        Notification::make()->danger()->title('Не удалось проверить часть ящиков')
                            ->body('Не синхронизированы: '.implode(', ', $errors).'. Подробности записаны в журнал.')
                            ->send();

                        return;
                    }

                    Notification::make()->success()->title('Почта проверена')
                        ->body("Новых писем: {$imported}; уже загружено ранее: {$skipped}.")->send();
                }),
            Action::make('compose')
                ->label('Написать письмо')
                ->icon('heroicon-o-pencil-square')
                ->color('primary')
                ->schema(array_merge([
                    Select::make('mailbox_id')
                        ->label('Отправить с ящика')
                        ->options(fn (): array => CrmMailbox::query()->visibleTo(auth()->user())->operatorSending()->where('is_enabled', true)->preferredSendingOrder()->pluck('email', 'id')->all())
                        ->default(fn (): ?int => CrmMailbox::query()->visibleTo(auth()->user())->operatorSending()->where('is_enabled', true)->preferredSendingOrder()->value('id'))
                        ->required(),
                    TextInput::make('participant_name')->label('Имя / компания получателя')->maxLength(255),
                ], CrmMailThreadResource::draftFields(true)))
                ->modalHeading('Новое исходящее письмо')
                ->modalDescription('Письмо можно отправить сразу или сохранить для дальнейшего редактирования.')
                ->modalWidth('6xl')
                ->modalSubmitActionLabel('Отправить письмо')
                ->extraModalFooterActions(fn (Action $action): array => [
                    $action->makeModalSubmitAction('saveDraft', arguments: ['save_as_draft' => true])
                        ->label('Сохранить в черновики')
                        ->icon('heroicon-o-document-text')
                        ->color('gray'),
                ])
                ->action(function (array $data, array $arguments): void {
                    try {
                        $thread = app(SupplierRequestMailDraftService::class)->create(
                            CrmMailbox::query()->visibleTo(auth()->user())->findOrFail($data['mailbox_id']),
                            auth()->user(),
                            CrmMailThreadResource::mergeRecipients($data, 'recipients', 'address_book_to'),
                            $data['subject'],
                            $data['body'],
                            $data['participant_name'] ?? null,
                            CrmMailThreadResource::mergeRecipients($data, 'cc', 'address_book_cc'),
                            $data['attachments'] ?? [],
                            $data['attachment_file_names'] ?? [],
                        );
                    } catch (Throwable $exception) {
                        Notification::make()->danger()->title('Письмо не сохранено')->body($exception->getMessage())->send();

                        return;
                    }

                    if ($arguments['save_as_draft'] ?? false) {
                        Notification::make()->success()->title('Письмо сохранено в черновики')
                            ->body('Его можно открыть, отредактировать и отправить позже.')->send();
                        $this->redirect(CrmMailThreadResource::getUrl('view', ['record' => $thread]));

                        return;
                    }

                    try {
                        app(CrmMailSender::class)->sendDraft($thread, auth()->user());
                        Notification::make()->success()->title('Письмо отправлено')->send();
                    } catch (Throwable $exception) {
                        Notification::make()
                            ->warning()
                            ->title('Письмо не отправлено и сохранено в черновиках')
                            ->body($exception->getMessage())
                            ->send();
                    }

                    $this->redirect(CrmMailThreadResource::getUrl('view', ['record' => $thread]));
                }),
            Action::make('empty_trash')
                ->label('Очистить корзину')
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->visible(fn (): bool => auth()->user()?->isAdmin() === true
                    && static::threadQueryForMailbox($this->selectedMailboxId(), CrmMailThread::onlyTrashed())->exists())
                ->requiresConfirmation()
                ->modalHeading('Очистить корзину полностью?')
                ->modalDescription('Все переписки в корзине и их письма будут удалены навсегда. Это действие нельзя отменить.')
                ->action(function (): void {
                    $query = static::threadQueryForMailbox($this->selectedMailboxId(), CrmMailThread::onlyTrashed());
                    $count = $query->count();
                    $query->get()->each(fn (CrmMailThread $thread) => $thread->forceDelete());

                    Notification::make()
                        ->success()
                        ->title('Корзина очищена')
                        ->body('Удалено переписок: '.$count)
                        ->send();
                }),
            Action::make('delete_all_spam')
                ->label('Удалить весь спам')
                ->icon('heroicon-o-no-symbol')
                ->color('danger')
                ->visible(fn (): bool => $this->activeTab === 'spam'
                    && static::threadQueryForMailbox($this->selectedMailboxId())
                        ->where('status', 'spam')
                        ->exists())
                ->requiresConfirmation()
                ->modalHeading('Удалить весь спам?')
                ->modalDescription('Все спам-переписки будут перемещены в корзину. До очистки корзины их можно будет восстановить.')
                ->action(function (): void {
                    $query = static::threadQueryForMailbox($this->selectedMailboxId())
                        ->where('status', 'spam');
                    $count = $query->count();
                    $query->get()->each(fn (CrmMailThread $thread) => $thread->delete());

                    Notification::make()
                        ->success()
                        ->title('Спам удалён')
                        ->body('В корзину перемещено переписок: '.$count)
                        ->send();
                }),
        ];
    }
}
