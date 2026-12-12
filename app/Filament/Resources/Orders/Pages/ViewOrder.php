<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Concerns\HasOrdersNavigation;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Actions\AssignOrderManagerAction;
use App\Filament\Resources\Orders\Actions\ManageOrderDealAction;
use App\Filament\Resources\Orders\Actions\AssignOrderToPartnerAction;
use App\Filament\Resources\Orders\Actions\CreateCommercialDocumentFromOrderAction;
use App\Filament\Resources\Orders\Actions\FindOrderItemAnalogAction;
use App\Filament\Resources\Orders\Actions\EvropochtaOrderActions;
use App\Filament\Resources\Orders\Actions\OneCOrderExportAction;
use App\Filament\Resources\Orders\Actions\OneCOrderLinkAction;
use App\Filament\Resources\Orders\Actions\OneCSupplierOrdersAction;
use App\Models\Order;
use App\Models\FinshopApplication;
use App\Models\OrderAccountingRequest;
use App\Models\OrderItem;
use App\Models\Supplier;
use App\Models\SupplierOrderRequest;
use App\Services\CrmMail\CrmMailSender;
use App\Services\CrmMail\SupplierRequestMailDraftService;
use App\Services\Orders\OrderAvailabilityConfirmation;
use App\Services\Orders\FinshopOrderSync;
use App\Services\Orders\FinshopOrderSubmission;
use App\Services\Orders\FinshopPortal;
use App\Services\Orders\OrderItemFulfillmentManager;
use App\Services\Orders\OrderItemFulfillmentPicker;
use App\Services\Orders\OrderNextStep;
use App\Services\Orders\OrderPortal;
use App\Services\Orders\OrderSettlementManager;
use App\Services\Orders\OrderWorkflow;
use App\Services\Orders\SupplierOrderRequestBuilder;
use App\Services\Orders\SupplierOrderRequestWorkflow;
use App\Services\Orders\SupplierReservationMailService;
use App\Services\Shipping\Evropochta;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Throwable;

class ViewOrder extends ViewRecord
{
    use HasOrdersNavigation;

    protected static string $resource = OrderResource::class;

    public function getSubheading(): ?string
    {
        return OrderResource::canEdit($this->record) ? null
            : 'Только просмотр: заказ ведёт другой менеджер. Передать заказ может администратор.';
    }

    protected array $extraBodyAttributes = ['class' => 'order-view-page'];

    #[Locked]
    public ?string $queueNextStep = null;

    #[Locked]
    public ?int $documentCheckTaskId = null;

    public function checkOneCDocuments(): void
    {
        abort_unless(OrderResource::canEdit($this->record), 403);
        $task = app(\App\Services\Integrations\OneCBridge\DocumentStatusTaskHandler::class)
            ->enqueueDocumentsCheck($this->record, auth()->user());
        $this->documentCheckTaskId = $task?->id;
        if (! $task) {
            Notification::make()->warning()->title('Нет документов 1С для проверки')->send();
        }
    }

    public function refreshOneCDocuments(): void
    {
        abort_unless(OrderResource::canEdit($this->record), 403);
        $task = \App\Models\OneCAgentTask::query()->find($this->documentCheckTaskId);
        if (! $task || $task->isActive()) {
            return;
        }
        $this->documentCheckTaskId = null;
        $this->reloadRecord();
        if ($task->status !== \App\Models\OneCAgentTask::DONE) {
            Notification::make()->danger()->title('Не удалось проверить документы 1С')
                ->body('Откройте задачу №'.$task->id.' в мосте 1С.')->persistent()->send();
            return;
        }
        $failedParts = collect(data_get($task->payload, 'queries', []))->keys()->filter(
            fn ($name) => (int) data_get($task->payload, 'parts.'.$name.'.code', 0) !== 200);
        if ($failedParts->isNotEmpty()) {
            Notification::make()->warning()->title('Часть состояний 1С не получена')
                ->body('Откройте задачу №'.$task->id.' в мосте 1С. Не получено: '.$failedParts->implode(', '))
                ->persistent()->send();
            return;
        }
        $blocker = app(\App\Services\Orders\OrderProcurement::class)->blocker($this->record);
        Notification::make()->color($blocker ? 'warning' : 'success')->title('Проверка 1С завершена')
            ->body($blocker ?: 'Документы проверены. Можно перейти к следующему шагу.')->send();
    }

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $step = request()->query('next-step');
        if (in_array($step, ['fulfillment', 'delivery'], true)) {
            $this->queueNextStep = $step;
        }
    }

    protected function resolveRecord(int|string $key): Order
    {
        return static::getResource()::getEloquentQuery()->with([
            'items.product.category',
            'items.product.ecokaminMoscowStock',
            'items.product.supplierProducts.supplier',
            'items.product.integrationProducts.source.supplier',
            'items.integrationProduct.source.supplier',
            'items.fulfillmentConfirmedBy',
            'items.currentAvailabilityCheckedBy',
            'items.fulfillmentSupplier.crmCounterparty.contactPoints',
            'fulfillmentHistory.item',
            'fulfillmentHistory.user',
            'fulfillmentHistory.previousSupplier',
            'latestSettlement.lines.orderItem',
            'latestSettlement.lines.supplier',
            'latestSettlement.confirmer',
            'supplierOrderRequests.items',
            'supplierOrderRequests.mailDraft',
            'supplierOrderRequests.creator',
            'supplierOrderRequests.sentBy',
            'supplierOrderRequests.statusUpdatedBy',
            'accountingRequests.mailThread',
            'accountingRequests.requestedBy',
            'accountingRequests.completedBy',
            'statusHistory.user',
            'finshopApplication',
            'customerReviews:id,order_id,is_approved,created_at',
            'managerComments.user',
            'user',
            'manager',
            'correctedBy',
            'procurementSentBy',
            'dealByInbox',
            'integrationDeliveries.source',
        ])->findOrFail($key);
    }

    public function getMaxContentWidth(): Width|string|null
    {
        return Width::Full;
    }

    public function nextStepAction(): ?Action
    {
        foreach (app(OrderNextStep::class)->actionCandidates($this->record) as $name) {
            $action = $this->cachedActions[$name] ?? null;

            if ($action?->isVisible() && $action->isAuthorized() && ! $action->isDisabled()) {
                return $action;
            }
        }

        return null;
    }

    /** @return array{item: OrderItem, message: ?string, count: int}|null */
    public function nextFulfillmentStep(): ?array
    {
        return app(OrderNextStep::class)->fulfillmentIssue($this->record);
    }

    public function nextCatalogStep(): ?array
    {
        return app(OrderNextStep::class)->catalogIssue($this->record);
    }

    public function openNextCatalogStep(): void
    {
        $item = $this->nextCatalogStep()['item'] ?? null;
        $items = $item ? $this->getSchema('infolist')?->getComponentByStatePath('items') : null;
        if (! $items instanceof \Filament\Infolists\Components\RepeatableEntry) {
            return;
        }
        foreach ($items->getItems() as $row) {
            if (! $row->getRecord()?->is($item)) {
                continue;
            }
            $action = $row->getComponentByStatePath('product_sku')?->getAction('orderItemOneC');
            if ($action?->isVisible() && $action->isAuthorized() && ! $action->isDisabled()) {
                $this->mountAction($action->getName(), [], $action->getContext());
            }

            return;
        }
    }

    public function openQueueNextStep(): void
    {
        $step = $this->queueNextStep;
        $this->queueNextStep = null;

        if ($step === 'fulfillment') {
            $this->openNextFulfillmentStep();
        } elseif ($step === 'delivery' && $this->nextFulfillmentStep() === null
            && $this->nextStepAction()?->getName() === 'prepareOrderDelivery') {
            $this->mountAction('prepareOrderDelivery');
        }
    }

    public function openNextFulfillmentStep(): void
    {
        $next = $this->nextFulfillmentStep();
        $item = $next['item'] ?? null;
        $items = $item ? $this->getSchema('infolist')?->getComponentByStatePath('items') : null;
        if (! $items instanceof \Filament\Infolists\Components\RepeatableEntry) {
            return;
        }

        foreach ($items->getItems() as $row) {
            if (! $row->getRecord()?->is($item)) {
                continue;
            }

            $action = $row->getComponentByStatePath('supply_supplier')?->getAction('assignItemSupplier');
            if ($action?->isVisible() && $action->isAuthorized() && ! $action->isDisabled()) {
                $this->mountAction($action->getName(), [
                    'reviewOwnStock' => $next['message'] !== null,
                    'fromNextStep' => true,
                ], $action->getContext());
            }

            return;
        }
    }

    public function pendingSupplierReply(): ?SupplierOrderRequest
    {
        return app(OrderNextStep::class)->pendingSupplierReply($this->record);
    }

    public function nextStepLabelAction(): ?Action
    {
        if ($this->record->status === 'cancelled') {
            return null;
        }

        $action = $this->cachedActions['printEvropochtaLabel_thermal'] ?? null;

        return $action?->isVisible() && $action->isAuthorized() ? $action : null;
    }

    public function refreshEvropochtaLabelStatus(): void
    {
        abort_unless(OrderResource::canEdit($this->record), 403);
        if ($this->nextStepLabelAction() !== null) {
            app(Evropochta::class)->checkLabelStatus($this->record->evropochta_tracking_number, 'thermal');
        }
    }

    public function refreshSupplierOrderStatus(): void
    {
        $this->reloadRecord();
    }

    public function getCachedHeaderActions(): array
    {
        $next = $this->nextStepAction();

        return array_values(array_filter(parent::getCachedHeaderActions(), fn (Action|ActionGroup $action): bool =>
            ! ($action instanceof Action && $action === $next)));
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->confirmFulfillmentAction(),
            $this->createFinshopApplicationAction(),
            Action::make('manageFinshopApplication')
                ->label(fn (): string => match (true) {
                    $this->record->finshopApplication !== null => 'Обновить статус Finshop',
                    filled($this->record->finshop_submission_number) => 'Проверить отправку Finshop',
                    default => 'Привязать заявку Finshop',
                })
                ->icon('heroicon-o-credit-card')
                ->authorize(fn (): bool => OrderResource::canEdit($this->record))
                ->visible(fn (): bool => FinshopApplication::supports($this->record)
                    && ! in_array($this->record->status, ['cancelled', 'completed', 'delivered'], true))
                ->disabled(fn (): bool => ! app(FinshopPortal::class)->enabled())
                ->tooltip(fn (): ?string => app(FinshopPortal::class)->enabled() ? null : 'Подключите Finshop в разделе «Интеграции».')
                ->schema(fn (): array => ($this->record->finshopApplication || filled($this->record->finshop_submission_number)) ? [] : [
                    TextInput::make('number')->label('Номер заявки Finshop')->placeholder('000-0000-000000')
                        ->required()->regex(FinshopApplication::NUMBER_PATTERN),
                ])
                ->action(function (array $data, Action $action, FinshopOrderSync $sync): void {
                    try {
                        $number = $this->record->finshopApplication?->number ?? $this->record->finshop_submission_number ?? $data['number'];
                        $application = $sync->refresh($this->record, $number, auth()->id());
                    } catch (\DomainException|\Illuminate\Contracts\Cache\LockTimeoutException $error) {
                        $this->reloadRecord();
                        Notification::make()->danger()->title($error instanceof \DomainException
                            ? $error->getMessage() : 'Заявка уже обрабатывается. Повторите проверку позже.')->send();
                        $action->halt();
                    }
                    $this->reloadRecord();
                    Notification::make()->success()->title('Finshop · '.$application->status)->send();
                }),
            Action::make('advanceWorkflow')
                ->label(fn (): string => app(OrderWorkflow::class)->step($this->record)['label'] ?? 'Следующий этап')
                ->icon(fn (): string => app(OrderWorkflow::class)->step($this->record)['icon'] ?? 'heroicon-o-arrow-right')
                ->color(fn (): string => app(OrderWorkflow::class)->step($this->record)['color'] ?? 'gray')
                ->extraAttributes(['class' => 'order-view-action order-view-action--primary'])
                ->visible(fn (): bool => app(OrderWorkflow::class)->step($this->record) !== null
                    && (! $this->record->usesGuidedFulfillment() || ! $this->record->needsFulfillmentConfirmation())
                    && ! $this->record->needsEvropochtaShipment()
                    && ! ($this->record->status === 'processing' && blank($this->record->onec_order_guid) && ! $this->record->is_internal
                        && \App\Models\IntegrationSource::where('code', 'onec')->where('is_active', true)->exists()))
                ->disabled(fn (): bool => app(OrderWorkflow::class)->blocker($this->record) !== null)
                ->tooltip(fn (): ?string => app(OrderWorkflow::class)->blocker($this->record))
                ->requiresConfirmation()
                ->modalHeading(fn (): string => app(OrderWorkflow::class)->step($this->record)['heading'] ?? 'Перейти к следующему этапу?')
                ->modalDescription(fn (): string => app(OrderWorkflow::class)->step($this->record)['description'] ?? '')
                ->modalSubmitActionLabel(fn (): string => app(OrderWorkflow::class)->step($this->record)['submit'] ?? 'Продолжить')
                ->action(function (): void {
                    try {
                        $result = app(OrderWorkflow::class)->advance($this->record, auth()->user());
                        $this->reloadRecord();

                        Notification::make()
                            ->success()
                            ->title($result['title'])
                            ->body($result['body'])
                            ->send();
                    } catch (\Throwable $exception) {
                        $this->reloadRecord();

                        Notification::make()
                            ->danger()
                            ->title('Не удалось перейти к следующему этапу')
                            ->body($exception->getMessage())
                            ->send();
                    }
                }),
            OneCOrderExportAction::make(),
            \App\Filament\Resources\Orders\Actions\PrepareOrderDeliveryAction::make(),
            OneCOrderLinkAction::make(),
            OneCSupplierOrdersAction::make(),
            ActionGroup::make([
                \App\Filament\Resources\Evropochta\ShipmentResource::recipientAction(),
                EvropochtaOrderActions::track(),
                EvropochtaOrderActions::printLabel('thermal'),
                EvropochtaOrderActions::printLabel('address'),
                EvropochtaOrderActions::prepare(),
                EvropochtaOrderActions::create(),
            ])
                ->label(fn (): string => \App\Services\Shipping\EvropochtaOrderShipment::canReissue($this->record) ? 'Переоформить Европочту' : (filled($this->record->evropochta_tracking_number) ? 'Европочта: ярлык и статус' : 'Оформить Европочту'))
                ->visible(fn (): bool => in_array($this->record->status, ['processing', 'shipped', 'delivered'], true)
                    && $this->record->delivery_type === 'evropochta')
                ->icon('heroicon-o-cube')
                ->color('gray')
                ->dropdownWidth(Width::Medium)
                ->button(),
            ActionGroup::make([
                FindOrderItemAnalogAction::make()
                    ->extraAttributes(['class' => 'order-view-action order-view-action--primary']),
            Action::make('buildSupplierRequests')
                ->label('Сформировать заявки')
                ->icon('heroicon-o-document-duplicate')
                ->color('primary')
                ->extraAttributes(['class' => 'order-view-action order-view-action--primary'])
                ->visible(fn (): bool => $this->record->items->contains(
                    fn (OrderItem $item): bool => in_array($item->fulfillment_route, ['supplier_purchase', 'direct_supplier'], true)
                        && $item->fulfillment_supplier_id !== null,
                ))
                ->requiresConfirmation()
                ->modalHeading('Сформировать черновики заявок поставщикам?')
                ->modalDescription('Позиции будут разделены по подтверждённому поставщику и способу исполнения. Ничего не отправляется поставщикам автоматически.')
                ->modalSubmitActionLabel('Сформировать черновики')
                ->action(function (): void {
                    $requests = app(SupplierOrderRequestBuilder::class)
                        ->buildDrafts($this->record, auth()->user());

                    $this->record->refresh();

                    Notification::make()
                        ->success()
                        ->title('Черновики заявок сформированы')
                        ->body('Создано или обновлено заявок: '.$requests->count().'. Письма доступны в «Почта и лиды» → «Черновики». Автоматической отправки не было.')
                        ->send();
                }),
            Action::make('emailSupplierReserve')
                ->authorize(fn (): bool => OrderResource::canEdit($this->record))
                ->label('Запросить резерв')
                ->icon('heroicon-o-envelope')
                ->color('success')
                ->extraAttributes(['class' => 'order-view-action order-view-action--primary'])
                ->visible(fn (): bool => $this->supplierRequestChoices() !== [])
                ->modalHeading('Отправить поставщику запрос резерва')
                ->modalDescription('Письмо уйдёт с order@kotlov.by. В нём будут позиции этого поставщика, входные цены и остатки из снимка заказа. Ответ сохранится в связанной переписке.')
                ->fillForm(function (): array {
                    $key = array_key_first($this->supplierRequestChoices());

                    return [
                        'supplier_route' => $key,
                        'recipient' => $key ? $this->supplierEmailForRequestKey($key) : null,
                        'note' => 'Просим подтвердить резерв и сообщить возможную дату отгрузки.',
                    ];
                })
                ->schema([
                    Select::make('supplier_route')
                        ->label('Поставщик и маршрут')
                        ->options(fn (): array => $this->supplierRequestChoices())
                        ->live()
                        ->afterStateUpdated(fn (?string $state, Set $set) => $set(
                            'recipient',
                            $state ? $this->supplierEmailForRequestKey($state) : null,
                        ))
                        ->required(),
                    TextInput::make('recipient')
                        ->label('Email поставщика')
                        ->email()
                        ->required(),
                    Textarea::make('note')
                        ->label('Комментарий поставщику')
                        ->rows(3)
                        ->maxLength(2000),
                ])
                ->modalSubmitActionLabel('Отправить запрос')
                ->action(function (array $data): void {
                    [$supplierId, $route] = explode('|', (string) $data['supplier_route'], 2);
                    app(\App\Services\Orders\OrderManagerAccess::class)->assertReserveRequestAllowed($this->record, auth()->user());
                    $requests = app(SupplierOrderRequestBuilder::class)
                        ->buildDrafts($this->record, auth()->user(), (int) $supplierId, $route);
                    $request = $requests->first(
                        fn (SupplierOrderRequest $candidate): bool => $candidate->supplier_id === (int) $supplierId
                            && $candidate->route === $route
                    );

                    if (! $request) {
                        throw new \RuntimeException('Не удалось сформировать заявку выбранному поставщику.');
                    }

                    $thread = app(SupplierReservationMailService::class)->sendOrderRequest(
                        $request,
                        auth()->user(),
                        $data['recipient'],
                        $data['note'] ?? null,
                    );

                    $this->reloadRecord();

                    Notification::make()
                        ->success()
                        ->title('Запрос резерва отправлен')
                        ->body('Письмо отправлено с order@kotlov.by. Переписка #'.$thread->id.' привязана к заявке и заказу.')
                        ->send();
                }),
            Action::make('recordSupplierEmailResponse')
                ->label('Ответ поставщика')
                ->icon('heroicon-o-inbox-arrow-down')
                ->color('info')
                ->extraAttributes(['class' => 'order-view-action order-view-action--primary'])
                ->authorize(fn (): bool => OrderResource::canEdit($this->record))
                ->visible(fn (): bool => $this->record->supplierOrderRequests
                    ->contains(fn (SupplierOrderRequest $request): bool => $request->awaitsReply()))
                ->modalHeading('Зафиксировать ответ поставщика')
                ->modalDescription('Письмо или переписка в мессенджере остаются у вас. Здесь фиксируется итог: резерв подтверждён или поставщик отказал.')
                ->fillForm(fn (array $arguments): array => [
                    'supplier_order_request_id' => $arguments['supplierOrderRequestId'] ?? null,
                ])
                ->schema([
                    Select::make('supplier_order_request_id')
                        ->label('Заявка')
                        ->options(fn (): array => $this->record->supplierOrderRequests
                            ->filter(fn (SupplierOrderRequest $request): bool => $request->awaitsReply())
                            ->mapWithKeys(fn (SupplierOrderRequest $request): array => [
                                $request->id => $request->number.' · '.$request->supplier_name,
                            ])->all())
                        ->required(),
                    Select::make('status')
                        ->label('Результат')
                        ->options([
                            'acknowledged' => 'Резерв подтверждён',
                            'rejected' => 'Поставщик отказал',
                        ])
                        ->required(),
                    Textarea::make('note')
                        ->label('Что подтвердил поставщик')
                        ->placeholder('Например: 2 шт. в резерве до 22.10, отгрузка после оплаты.')
                        ->rows(3)
                        ->required()
                        ->maxLength(2000),
                ])
                ->modalSubmitActionLabel('Сохранить ответ')
                ->action(function (array $data): void {
                    $request = $this->record->supplierOrderRequests()
                        ->where('status', 'sent')
                        ->whereIn('transfer_mode', SupplierOrderRequest::REPLY_MODES)
                        ->findOrFail($data['supplier_order_request_id']);

                    app(SupplierOrderRequestWorkflow::class)->recordEmailResponse(
                        $request,
                        $data['status'],
                        auth()->user(),
                        $data['note'],
                    );
                    $this->reloadRecord();

                    Notification::make()
                        ->success()
                        ->title($data['status'] === 'acknowledged' ? 'Резерв подтверждён' : 'Отказ поставщика сохранён')
                        ->send();
                }),
            Action::make('publishSupplierRequest')
                ->label('Передать поставщику')
                ->icon('heroicon-o-paper-airplane')
                ->color('success')
                ->extraAttributes(['class' => 'order-view-action order-view-action--primary'])
                ->visible(fn (): bool => $this->record->supplierOrderRequests->contains('status', 'draft'))
                ->modalHeading('Передать заявку в кабинет поставщика?')
                ->modalDescription('После подтверждения заявка станет видна только пользователям выбранного поставщика. Внешнее письмо или сообщение автоматически не отправляется.')
                ->schema([
                    Select::make('supplier_order_request_id')
                        ->label('Черновик заявки')
                        ->options(fn (): array => $this->record->supplierOrderRequests
                            ->where('status', 'draft')
                            ->mapWithKeys(fn (SupplierOrderRequest $request): array => [
                                $request->id => $request->number.' · '.$request->supplier_name.' · '.$request->item_count.' поз.',
                            ])->all())
                        ->required(),
                    Textarea::make('note')
                        ->label('Комментарий поставщику')
                        ->rows(3)
                        ->maxLength(2000),
                ])
                ->modalSubmitActionLabel('Подтвердить передачу')
                ->action(function (array $data): void {
                    $request = $this->record->supplierOrderRequests()
                        ->where('status', 'draft')
                        ->findOrFail($data['supplier_order_request_id']);

                    app(SupplierOrderRequestWorkflow::class)->publish(
                        $request,
                        auth()->user(),
                        $data['note'] ?? null,
                    );

                    $this->record->refresh()->load([
                        'supplierOrderRequests.items',
                        'supplierOrderRequests.creator',
                        'supplierOrderRequests.sentBy',
                        'supplierOrderRequests.statusUpdatedBy',
                    ]);

                    Notification::make()
                        ->success()
                        ->title('Заявка передана поставщику')
                        ->body('Она опубликована в изолированном кабинете поставщика. Автоматического письма не отправлялось.')
                        ->send();
                }),
            ])
                ->label('Исполнение и закупки')
                ->icon('heroicon-o-truck')
                ->color('gray')
                ->button(),
            ActionGroup::make([
                CreateCommercialDocumentFromOrderAction::make(),
                Action::make('printProcurement')
                ->label('Печать для закупок')
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->url(fn (): string => route('admin.orders.procurement', ['order' => $this->record]))
                ->openUrlInNewTab(),
                Action::make('emailProcurement')
                ->label('Отправить в закупки')
                ->icon('heroicon-o-paper-airplane')
                ->color('info')
                ->modalHeading('Отправить закупочный лист')
                ->modalDescription('Письмо уйдёт с order@kotlov.by. В защищённой ссылке всегда отображаются текущие поставщики, входные цены, контакты и статусы исполнения.')
                ->fillForm(fn (): array => [
                    'recipient' => $this->record->procurement_recipient ?: config('services.procurement.email'),
                    'note' => null,
                ])
                ->schema([
                    TextInput::make('recipient')
                        ->label('Email отдела закупок')
                        ->email()
                        ->required(),
                    Textarea::make('note')
                        ->label('Комментарий')
                        ->rows(3)
                        ->maxLength(2000),
                    Select::make('availability_status')
                        ->label('Решение по наличию всех позиций')
                        ->options([
                            'available' => 'Наличие подтверждено',
                            'reserved' => 'Всё зарезервировано',
                        ])
                        ->required(),
                    Checkbox::make('availability_confirmation')
                        ->label('Подтверждаю: поставщики выбраны, наличие или резерв проверены по всем позициям')
                        ->accepted()
                        ->required(),
                ])
                ->modalSubmitActionLabel('Отправить')
                ->action(function (array $data): void {
                    $user = auth()->user();
                    $this->confirmAvailabilityBeforeShare($data['availability_status'], $data['note'] ?? null);
                    $portal = app(OrderPortal::class);
                    $portalLink = $portal->publish($this->record, $user);
                    $thread = app(SupplierRequestMailDraftService::class)->createOrderProcurementDraft(
                        $this->record,
                        $user,
                        $data['recipient'],
                        'Закупка по заказу '.$this->record->number,
                        $this->procurementEmailBody($portal->url($portalLink), $data['note'] ?? null),
                    );
                    app(CrmMailSender::class)->sendOrderProcurementDraft($thread, $user);

                    $this->record->forceFill([
                        'procurement_sent_at' => now(),
                        'procurement_sent_by' => $user->id,
                        'procurement_recipient' => mb_strtolower(trim($data['recipient'])),
                    ])->save();
                    $this->reloadRecord();

                    Notification::make()
                        ->success()
                        ->title('Закупочный лист отправлен')
                        ->body('Получатель: '.$data['recipient'])
                        ->send();
                }),
                Action::make('sendAccountingPaymentRequest')
                    ->label('Передать счёт в бухгалтерию')
                    ->icon('heroicon-o-banknotes')
                    ->color('warning')
                    ->modalHeading('Поручение бухгалтерии на оплату')
                    ->modalDescription('Письмо и документ будут отправлены с order@kotlov.by и останутся связанными с заказом.')
                    ->fillForm(fn (): array => [
                        'recipient' => config('services.accounting.email', 'buh-sbg@yandex.ru'),
                        'amount' => $this->accountingSuggestedAmount(),
                        'due_date' => now()->addWeekdays(2)->toDateString(),
                        'comment' => null,
                    ])
                    ->schema([
                        TextInput::make('recipient')
                            ->label('Email бухгалтерии')
                            ->email()
                            ->required(),
                        TextInput::make('amount')
                            ->label('Сумма к оплате, BYN')
                            ->numeric()
                            ->minValue(0.01),
                        DatePicker::make('due_date')
                            ->label('Оплатить до')
                            ->native(false),
                        FileUpload::make('attachments')
                            ->label('Счёт или другой документ на оплату')
                            ->disk('local')
                            ->directory('crm-mail-attachments/accounting')
                            ->visibility('private')
                            ->multiple()
                            ->required()
                            ->maxFiles(5)
                            ->maxSize(15360)
                            ->acceptedFileTypes([
                                'application/pdf',
                                'image/jpeg',
                                'image/png',
                                'image/webp',
                                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                                'application/vnd.ms-excel',
                                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                                'application/msword',
                            ])
                            ->storeFileNamesIn('attachment_file_names')
                            ->helperText('PDF, фото или Excel. До 5 файлов, каждый не более 15 МБ.'),
                        Textarea::make('comment')
                            ->label('Комментарий бухгалтеру')
                            ->placeholder('Например: оплатить после подтверждения резерва, назначение платежа…')
                            ->rows(3)
                            ->maxLength(2000),
                    ])
                    ->modalSubmitActionLabel('Отправить поручение')
                    ->action(function (array $data): void {
                        $user = auth()->user();
                        $recipient = mb_strtolower(trim((string) $data['recipient']));

                        try {
                            [$thread, $request] = DB::transaction(function () use ($data, $user, $recipient): array {
                                $thread = app(SupplierRequestMailDraftService::class)->createOrderAccountingDraft(
                                    $this->record,
                                    $user,
                                    $recipient,
                                    'Оплата поставщику — заказ '.$this->record->number,
                                    $this->accountingEmailBody($data),
                                    $data['attachments'] ?? [],
                                    $data['attachment_file_names'] ?? [],
                                );
                                $request = $this->record->accountingRequests()->create([
                                    'mail_thread_id' => $thread->id,
                                    'requested_by_user_id' => $user->id,
                                    'recipient_email' => $recipient,
                                    'amount' => filled($data['amount'] ?? null) ? (float) $data['amount'] : null,
                                    'due_date' => $data['due_date'] ?? null,
                                    'status' => 'draft',
                                    'comment' => $data['comment'] ?? null,
                                ]);

                                return [$thread, $request];
                            });
                        } catch (Throwable $exception) {
                            report($exception);
                            Notification::make()
                                ->danger()
                                ->title('Не удалось сохранить поручение')
                                ->body($exception->getMessage())
                                ->send();

                            return;
                        }

                        try {
                            app(CrmMailSender::class)->sendOrderAccountingDraft($thread, $user);
                            $request->update(['status' => 'sent', 'sent_at' => now(), 'last_error' => null]);
                            $this->record->statusHistory()->create([
                                'user_id' => $user->id,
                                'status_from' => $this->record->status,
                                'status_to' => $this->record->status,
                                'comment' => 'Счёт поставщика передан в бухгалтерию · поручение №'.$request->id
                                    .' · '.$recipient
                                    .(filled($data['amount'] ?? null) ? ' · '.number_format((float) $data['amount'], 2, ',', ' ').' BYN' : ''),
                            ]);
                            Notification::make()->success()->title('Поручение отправлено в бухгалтерию')->body($recipient)->send();
                        } catch (Throwable $exception) {
                            $request->update(['last_error' => $exception->getMessage()]);
                            $this->record->statusHistory()->create([
                                'user_id' => $user->id,
                                'status_from' => $this->record->status,
                                'status_to' => $this->record->status,
                                'comment' => 'Счёт поставщика прикреплён к заказу, но письмо в бухгалтерию не отправлено · поручение №'.$request->id,
                            ]);
                            Notification::make()->warning()->title('Поручение сохранено, но письмо не отправлено')->body($exception->getMessage())->send();
                        }

                        $this->reloadRecord();
                    }),
                Action::make('completeAccountingPaymentRequest')
                    ->label('Отметить оплату поставщику')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (): bool => $this->record->accountingRequests->where('status', 'sent')->isNotEmpty())
                    ->schema([
                        Select::make('accounting_request_id')
                            ->label('Поручение')
                            ->options(fn (): array => $this->record->accountingRequests
                                ->where('status', 'sent')
                                ->mapWithKeys(fn (OrderAccountingRequest $request): array => [
                                    $request->id => '№'.$request->id.' · '.($request->amount !== null ? number_format((float) $request->amount, 2, '.', ' ').' BYN' : 'сумма не указана').' · '.$request->recipient_email,
                                ])->all())
                            ->required(),
                        Textarea::make('comment')
                            ->label('Комментарий об оплате')
                            ->rows(2)
                            ->maxLength(1000),
                    ])
                    ->modalSubmitActionLabel('Подтвердить оплату')
                    ->action(function (array $data): void {
                        $request = $this->record->accountingRequests()->where('status', 'sent')->findOrFail($data['accounting_request_id']);
                        $request->update([
                            'status' => 'paid',
                            'completed_by_user_id' => auth()->id(),
                            'completed_at' => now(),
                            'comment' => collect([$request->comment, $data['comment'] ?? null])->filter()->implode("\n"),
                        ]);
                        $this->reloadRecord();
                        Notification::make()->success()->title('Оплата поставщику отмечена')->send();
                    }),
                Action::make('confirmSettlement')
                    ->label('Зафиксировать взаиморасчёт')
                    ->icon('heroicon-o-banknotes')
                    ->color('success')
                    ->extraAttributes(['class' => 'order-view-action order-view-action--primary'])
                    ->modalHeading('Подтверждение экономики и взаиморасчётов')
                    ->modalDescription('Будет создана неизменяемая версия расчёта. Если маршрут, поставщик, цена или комиссия изменятся, текущая версия останется в истории и потребуется новая.')
                    ->schema([
                        TextInput::make('delivery_cost')
                            ->label('Фактический расход на доставку, BYN')
                            ->numeric()
                            ->minValue(0)
                            ->default(0)
                            ->required()
                            ->helperText('Введите 0 явно, если расхода нет.'),
                        TextInput::make('payment_fee')
                            ->label('Эквайринг / комиссия оплаты, BYN')
                            ->numeric()
                            ->minValue(0)
                            ->default(0)
                            ->required()
                            ->helperText('Введите 0 явно, если расхода нет.'),
                        TextInput::make('refund_total')
                            ->label('Возвраты и компенсации, BYN')
                            ->numeric()
                            ->minValue(0)
                            ->default(0)
                            ->required()
                            ->helperText('Введите 0 явно, если возвратов нет.'),
                        Textarea::make('note')
                            ->label('Основание / комментарий')
                            ->rows(3)
                            ->maxLength(2000),
                    ])
                    ->requiresConfirmation()
                    ->modalSubmitActionLabel('Зафиксировать новую версию')
                    ->action(function (array $data): void {
                        $settlement = app(OrderSettlementManager::class)->confirm(
                            $this->record,
                            (float) $data['delivery_cost'],
                            (float) $data['payment_fee'],
                            (float) $data['refund_total'],
                            auth()->user(),
                            $data['note'] ?? null,
                        );

                        $this->record->refresh()->load([
                            'items.fulfillmentSupplier',
                            'latestSettlement.lines.orderItem',
                            'latestSettlement.lines.supplier',
                            'latestSettlement.confirmer',
                        ]);

                        Notification::make()
                            ->success()
                            ->title('Взаиморасчёт зафиксирован')
                            ->body('Версия '.$settlement->version.' · прибыль '.number_format((float) $settlement->net_profit, 2, '.', ' ').' BYN.')
                            ->send();
                    }),
            ])
                ->label('Документы и расчёты')
                ->icon('heroicon-o-document-text')
                ->color('gray')
                ->button(),
            ActionGroup::make([
                ManageOrderDealAction::make()->label('Контроль заказа'),
            \App\Filament\Resources\Orders\Actions\VamExpressOrderActions::make()
                ->label(fn (): string => $this->record->delivery_type === 'vam_express' ? 'ВАМ: отправление и статус' : 'Выбрать ВАМ Экспресс')
                ->visible(fn (): bool => $this->record->status === 'processing'
                    || ($this->record->delivery_type === 'vam_express' && in_array($this->record->status, ['shipped', 'delivered'], true))),

                $this->confirmSingleFulfillmentAction(),
                \App\Filament\Resources\Orders\Actions\InternalOrderActions::confirm()
                    ->label(fn (): string => $this->record->is_internal ? 'Подтвердить внутренний заказ' : 'Перевести во внутренний заказ')
                    ->visible(fn (): bool => $this->record->dealIsActive() && ($this->record->is_internal
                        ? $this->record->needsFulfillmentConfirmation()
                        : in_array($this->record->status, ['new', 'checking', 'confirmed'], true))),
                \App\Filament\Resources\Orders\Actions\InternalOrderActions::complete(),
                AssignOrderToPartnerAction::make(),
                \App\Filament\Resources\Orders\Actions\OrderReviewLinkAction::make()
                    ->visible(fn (): bool => $this->record->canRequestCustomerReview()),
                \App\Filament\Resources\Orders\Actions\OrderReviewSmsAction::make()
                    ->visible(fn (): bool => $this->record->canRequestCustomerReview()),
                ActionGroup::make([
                    Action::make('publishOrderOnline')
                        ->label('Создать ссылку и QR заказа')
                        ->icon('heroicon-o-qr-code')
                        ->color('primary')
                        ->visible(fn (): bool => ! $this->orderPortalIsComplete())
                        ->modalHeading('Создать ссылку на подтверждённый заказ')
                        ->modalDescription('Перед публикацией менеджер обязан подтвердить поставщиков и наличие всех позиций.')
                        ->schema([
                            Select::make('availability_status')
                                ->label('Решение по наличию всех позиций')
                                ->options([
                                    'available' => 'Наличие подтверждено',
                                    'reserved' => 'Всё зарезервировано',
                                ])
                                ->required(),
                            Checkbox::make('availability_confirmation')
                                ->label('Подтверждаю: поставщики выбраны, наличие или резерв проверены по всем позициям')
                                ->accepted()
                                ->required(),
                        ])
                        ->modalSubmitActionLabel('Подтвердить и создать ссылку')
                        ->action(function (array $data): void {
                            try {
                                $this->confirmAvailabilityBeforeShare($data['availability_status']);
                                $portal = app(OrderPortal::class);
                                $link = $portal->publish($this->record, auth()->user());
                                Notification::make()
                                    ->success()
                                    ->title('Онлайн-заказ и QR готовы')
                                    ->body($portal->url($link))
                                    ->persistent()
                                    ->send();
                            } catch (Throwable $exception) {
                                Notification::make()->danger()->title('Не удалось создать доступ')->body($exception->getMessage())->send();
                            }
                        }),
                    Action::make('showOrderQr')
                        ->label('Показать QR и ссылку')
                        ->icon('heroicon-o-qr-code')
                        ->color('gray')
                        ->visible(fn (): bool => ! $this->orderPortalIsComplete()
                            && $this->record->portalLinks()->whereNull('revoked_at')->where('expires_at', '>', now())->exists())
                        ->modalHeading(fn (): string => 'Онлайн-заказ '.$this->record->number)
                        ->modalDescription('QR и ссылка ведут на одну защищённую страницу всего заказа, как в онлайн-КП.')
                        ->modalWidth(Width::Large)
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Закрыть')
                        ->modalContent(function () {
                            $link = $this->record->portalLinks()
                                ->whereNull('revoked_at')->where('expires_at', '>', now())->latest('id')->firstOrFail();
                            $portal = app(OrderPortal::class);

                            return view('filament.resources.orders.online-access', [
                                'order' => $this->record,
                                'url' => $portal->url($link),
                                'qr' => $portal->qrDataUri($link),
                                'expiresAt' => $link->expires_at,
                            ]);
                        }),
                    Action::make('previewOrderOnline')
                        ->label('Предпросмотр заказа')
                        ->icon('heroicon-o-eye')
                        ->color('gray')
                        ->visible(fn (): bool => ! $this->orderPortalIsComplete()
                            && $this->record->portalLinks()->whereNull('revoked_at')->where('expires_at', '>', now())->exists())
                        ->url(fn (): string => route('admin.orders.online-preview', $this->record))
                        ->openUrlInNewTab(),
                    Action::make('printOrderOnline')
                        ->label('Печать онлайн-заказа')
                        ->icon('heroicon-o-printer')
                        ->color('gray')
                        ->visible(fn (): bool => ! $this->orderPortalIsComplete()
                            && $this->record->portalLinks()->whereNull('revoked_at')->where('expires_at', '>', now())->exists())
                        ->url(function (): string {
                            $link = $this->record->portalLinks()
                                ->whereNull('revoked_at')->where('expires_at', '>', now())->latest('id')->firstOrFail();

                            return app(OrderPortal::class)->printUrl($link);
                        })
                        ->openUrlInNewTab(),
                    Action::make('revokeOrderOnline')
                        ->label('Отозвать онлайн-доступ')
                        ->icon('heroicon-o-lock-closed')
                        ->color('danger')
                        ->visible(fn (): bool => $this->record->portalLinks()
                            ->whereNull('revoked_at')->where('expires_at', '>', now())->exists())
                        ->requiresConfirmation()
                        ->action(function (): void {
                            $link = $this->record->portalLinks()->whereNull('revoked_at')->latest('id')->firstOrFail();
                            app(OrderPortal::class)->revoke($link);
                            Notification::make()->success()->title('Онлайн-доступ к заказу отозван')->send();
                        }),
                ])->dropdown(false),
            Action::make('addManagerComment')
                ->label('Добавить комментарий')
                ->icon('heroicon-o-chat-bubble-left-right')
                ->color('info')
                ->schema([
                    Textarea::make('comment')
                        ->label('Комментарий сотрудника')
                        ->rows(3)
                        ->minLength(2)
                        ->maxLength(2000)
                        ->required(),
                ])
                ->modalHeading('Комментарий к заказу')
                ->modalSubmitActionLabel('Добавить')
                ->action(function (array $data): void {
                    $user = auth()->user();
                    $timezone = config('app.display_timezone', 'Europe/Minsk');
                    $body = trim((string) $data['comment']);
                    $note = '['.now()->timezone($timezone)->format('d.m.Y H:i').'] '
                        .($user?->name ?: 'Сотрудник').' — Комментарий менеджера: '
                        .$body;
                    $comment = filled($this->record->admin_comment)
                        ? rtrim((string) $this->record->admin_comment)."\n\n".$note
                        : $note;

                    DB::transaction(function () use ($user, $body, $comment): void {
                        $this->record->managerComments()->create([
                            'user_id' => $user?->id,
                            'author_name' => $user?->name ?: 'Сотрудник',
                            'body' => $body,
                        ]);
                        // Поле оставляем как совместимый снимок для старых экспортов.
                        $this->record->forceFill(['admin_comment' => $comment])->save();
                    });
                    $this->reloadRecord();

                    Notification::make()->success()->title('Комментарий добавлен')->send();
                }),
            Action::make('closeAsIrrelevant')
                ->label('Отметить причину')
                ->icon('heroicon-o-no-symbol')
                ->color('danger')
                ->extraAttributes(['class' => 'order-view-action order-view-action--danger'])
                ->visible(fn (): bool => $this->record->canBeClosedAsIrrelevant())
                ->modalHeading('Закрыть заказ без удаления?')
                ->modalDescription('Заказ получит статус «Отменён» и попадёт в архив. Причина, автор и время сохранятся в истории.')
                ->schema([
                    Select::make('reason_type')
                        ->label('Основание')
                        ->options(Order::CLOSURE_REASONS)
                        ->native(false)
                        ->required(),
                    Textarea::make('reason')
                        ->label('Комментарий')
                        ->placeholder('Необязательно. Добавьте детали, если они нужны менеджеру.')
                        ->rows(3)
                        ->maxLength(1000),
                ])
                ->modalSubmitActionLabel('Отметить и закрыть заказ')
                ->action(function (array $data): void {
                    $this->record->markIrrelevant($data['reason'] ?? '', $data['reason_type']);
                    $this->reloadRecord();

                    Notification::make()
                        ->success()
                        ->title('Заказ закрыт и перемещён в архив')
                        ->send();
                }),
            Action::make('closeAfterDeliveryRefusal')
                ->label('Отказ при доставке')
                ->icon('heroicon-o-truck')
                ->color('danger')
                ->extraAttributes(['class' => 'order-view-action order-view-action--danger'])
                ->visible(fn (): bool => $this->record->canBeClosedAfterDeliveryRefusal())
                ->modalHeading('Клиент отказался принять заказ?')
                ->modalDescription('Заказ получит статус «Отменён» и попадёт в архив. Причина, сотрудник и время сохранятся в истории.')
                ->schema([
                    Textarea::make('reason')
                        ->label('Причина отказа при доставке')
                        ->placeholder('Например: клиент отказался принимать товар при получении.')
                        ->rows(3)
                        ->minLength(3)
                        ->maxLength(1000)
                        ->required(),
                ])
                ->requiresConfirmation()
                ->modalSubmitActionLabel('Зафиксировать отказ')
                ->action(function (array $data): void {
                    $this->record->markDeliveryRefused($data['reason']);
                    $this->reloadRecord();

                    Notification::make()
                        ->success()
                        ->title('Отказ при доставке сохранён')
                        ->body('Заказ отменён и перемещён в архив.')
                        ->send();
                }),
            Action::make('prepareAssistantReview')->label('Внутренний разбор ассистента')
                ->icon('heroicon-o-sparkles')
                ->visible(fn (): bool => OrderResource::canEdit($this->record)
                    && app(\App\Services\Orders\OrderAssistantReview::class)->blocker($this->record) === null)
                ->requiresConfirmation()->modalHeading('Разобрать только этот заказ')
                ->modalDescription('Назначим служебного исполнителя первого этапа и сохраним внутреннюю сводку. Менеджер, статус, цены и наличие не меняются. Запросов, резервов, счетов и отправок не будет.')
                ->modalSubmitActionLabel('Подготовить внутреннюю сводку')
                ->action(function (): void {
                    try {
                        app(\App\Services\Orders\OrderAssistantReview::class)->prepare($this->record->id, auth()->user());
                        $this->reloadRecord();
                        Notification::make()->success()->title('Внутренняя сводка подготовлена')
                            ->body('Наличие клиенту не подтверждено. Следующий шаг указан в сводке.')->send();
                    } catch (\RuntimeException $e) {
                        Notification::make()->warning()->title('Разбор не выполнен')->body($e->getMessage())->send();
                    }
                }),
            AssignOrderManagerAction::make(),
            EditAction::make('correctOrder')
                ->label('Корректировать заказ')
                ->icon('heroicon-o-pencil-square')
                ->visible(fn (): bool => in_array($this->record->status, ['new', 'checking'], true))
                ->extraAttributes(['class' => 'order-view-action order-view-action--edit']),
            EditAction::make()
                ->label('Редактировать заказ')
                ->icon('heroicon-o-pencil-square')
                ->visible(fn (): bool => ! in_array($this->record->status, ['new', 'checking'], true))
                ->extraAttributes(['class' => 'order-view-action order-view-action--edit']),
            ])
                ->label('Ещё')
                ->icon('heroicon-o-ellipsis-horizontal')
                ->color('gray')
                ->dropdownWidth(Width::Medium)
                ->dropdownMaxHeight('65vh')
                ->button(),
        ];
    }

    private function confirmFulfillmentAction(): Action
    {
        $action = Action::make('confirmFulfillment')->label('Подтвердить исполнение')
            ->icon('heroicon-o-check-badge')->color('primary')
            ->extraAttributes(['class' => 'order-view-action order-view-action--primary'])
            ->authorize(fn (): bool => OrderResource::canEdit($this->record))
            ->disabled(fn (): bool => ! $this->record->needsFulfillmentConfirmation())
            ->visible(fn (): bool => $this->record->needsFulfillmentConfirmation() && in_array($this->record->status, ['new', 'checking', 'confirmed'], true));

        if ($this->record->needsFulfillmentConfirmation() && in_array($this->record->status, ['new', 'checking', 'confirmed'], true)
            && app(\App\Services\Orders\WholeOrderFulfillment::class)->canConfirmFromOwnStock($this->record)) {
            return $action->action(function (): void {
                $service = app(\App\Services\Orders\WholeOrderFulfillment::class);
                try {
                    $result = $service->confirm($this->record, auth()->user(), $service->fingerprint($this->record), requireOwnStock: true);
                } catch (ValidationException $exception) {
                    $this->reloadRecord();
                    Notification::make()->warning()->title('Проверьте исполнение заказа')
                        ->body(collect($exception->errors())->flatten()->first())->persistent()->send();

                    return;
                }
                $this->showFulfillmentConfirmation($result);
            });
        }

        return $action->requiresConfirmation()
            ->modalHeading('Подтвердить исполнение заказа')->modalWidth(Width::FiveExtraLarge)
            ->modalDescription('Проверьте источник и доступное количество. Недостающие позиции останутся в заказе с ожиданием поступления. После подтверждения можно передать заказ в исполнение.')
            ->modalSubmitActionLabel('Подтвердить исполнение')
            ->fillForm(fn (): array => [
                'fingerprint' => app(\App\Services\Orders\WholeOrderFulfillment::class)->fingerprint($this->record),
                'planned_delivery_date' => $this->record->planned_delivery_date?->format('Y-m-d'),
            ])
            ->schema([
                Hidden::make('fingerprint')->required(),
                Placeholder::make('whole_order_plan')->label('Все позиции заказа')
                    ->content(fn () => view('filament.resources.orders.whole-fulfillment-preview', [
                        'plan' => app(\App\Services\Orders\WholeOrderFulfillment::class)->preview($this->record),
                    ])),
                DatePicker::make('expected_date')->label('Ориентировочное поступление недостающих товаров')->minDate(today())
                    ->helperText('Дата поступления на склад. Ориентировочная отправка покупателю указывается отдельно.'),
                DatePicker::make('planned_delivery_date')->label('Ориентировочная отправка заказа')->minDate(today())->live()
                    ->visible(fn (): bool => $this->record->delivery_type !== 'pickup')
                    ->helperText('Плановая дата передачи в доставку. Если не выбрана, дату уточнит менеджер.'),
                Placeholder::make('confirmation_sms')->label('СМС покупателю')
                    ->content(function (Get $get): string {
                        $preview = clone $this->record;
                        $preview->planned_delivery_date = $get('planned_delivery_date');

                        return app(\App\Services\Orders\OrderStatusSmsNotifier::class)->confirmationMessage($preview);
                    }),
                Textarea::make('customer_note')->label('Комментарий клиенту')->rows(2)->maxLength(1000)
                    ->helperText('Этот текст попадёт в письмо и личный кабинет. Входные цены и служебные комментарии не отправляются.'),
            ])->action(function (array $data): void {
                $result = app(\App\Services\Orders\WholeOrderFulfillment::class)->confirm($this->record, auth()->user(), $data['fingerprint'], $data['expected_date'] ?? null, $data['customer_note'] ?? null,
                    deliveryPlan: ['planned_delivery_date' => $data['planned_delivery_date'] ?? null]);
                $this->showFulfillmentConfirmation($result);
            });
    }

    private function showFulfillmentConfirmation(array $result): void
    {
        $this->reloadRecord();
        $notification = Notification::make()->title('Исполнение заказа подтверждено')
            ->body(($result['notified'] ? 'Клиенту подготовлено письмо по всем позициям. ' : 'Позиции сохранены. ').($result['reservation_warning'] ?? 'Следующий шаг — передать заказ в исполнение.'));
        if ($result['reservation_warning']) {
            $notification->warning()->persistent();
        } else {
            $notification->success();
        }
        $notification->send();
    }

    private function confirmSingleFulfillmentAction(): Action
    {
        return Action::make('confirmItemFulfillment')
            ->label('Подтвердить отдельную позицию')
            ->icon('heroicon-o-check-badge')
            ->color('primary')
            ->extraAttributes(['class' => 'order-view-action order-view-action--primary'])
            ->authorize(fn (): bool => OrderResource::canEdit($this->record))
            ->visible(fn (): bool => $this->record->needsFulfillmentConfirmation())
            ->disabled(fn (): bool => ! $this->record->needsFulfillmentConfirmation())
            ->modalHeading('Подтвердить исполнение позиции')
            ->modalSubmitActionLabel('Подтвердить исполнение')
            ->fillForm(function (): array {
                $item = $this->record->items->first(fn (OrderItem $item): bool => blank($item->fulfillment_confirmed_at));

                return $item ? ['order_item_id' => $item->id] + $this->fulfillmentDefaults($item) : [];
            })
            ->schema([
                Select::make('order_item_id')->label('Позиция заказа')
                    ->options(fn (): array => $this->record->items
                        ->filter(fn (OrderItem $item): bool => blank($item->fulfillment_confirmed_at))
                        ->mapWithKeys(fn (OrderItem $item): array => [$item->id => $item->product_name.' · '.($item->product_sku ?: 'без артикула')])
                        ->all())
                    ->searchable()->required()->live()
                    ->afterStateUpdated(function ($state, Set $set): void {
                        foreach ($this->fulfillmentDefaults($this->record->items->find((int) $state)) as $field => $value) {
                            $set($field, $value);
                        }
                    }),
                Select::make('fulfillment_route')->label('Как исполняем')
                    ->options(OrderItem::FULFILLMENT_ROUTES)->required()->live()
                    ->afterStateUpdated(function (Get $get, Set $set): void {
                        $item = $this->record->items->find((int) $get('order_item_id'));
                        $supplierId = $item?->product_id || $get('fulfillment_route') === 'own_stock'
                            ? array_key_first($this->fulfillmentOffers($get)) : null;
                        $set('supplier_id', $supplierId);
                        $this->fillFulfillmentOffer($get, $set, $supplierId);
                    }),
                Select::make('supplier_id')->label('Поставщик')
                    ->options(fn (Get $get): array => array_map(fn (array $offer): string => $offer['label'], $this->fulfillmentOffers($get)))
                    ->visible(fn (Get $get): bool => in_array($get('fulfillment_route'), ['supplier_purchase', 'direct_supplier'], true))
                    ->required()->searchable()->live()
                    ->helperText(fn (Get $get): string => $this->record->items->find((int) $get('order_item_id'))?->product_id
                        ? 'Показаны поставщики этой позиции. Для разовой закупки используйте «Назначить поставщика» в строке товара.'
                        : 'Позиция без карточки товара. Выберите поставщика вручную.')
                    ->afterStateUpdated(fn (Get $get, Set $set, $state) => $this->fillFulfillmentOffer($get, $set, $state)),
                Placeholder::make('fulfillment_source')->label('Склад и остаток')
                    ->visible(fn (Get $get): bool => filled($get('fulfillment_route')))
                    ->content(function (Get $get): string {
                        $offers = $this->fulfillmentOffers($get);
                        $offer = $offers[$get('supplier_id')] ?? ($get('fulfillment_route') === 'own_stock' ? reset($offers) : null);
                        if (! $offer) {
                            return 'Источник для позиции не определён.';
                        }

                        $stock = $offer['quantity'] === null ? 'Точный остаток не подтверждён' : 'Подтверждённый остаток: '.$offer['quantity'].' шт.';

                        return implode(' · ', array_filter([$offer['label'], $offer['source'], $stock]));
                    }),
                Select::make('availability_status')->label('Наличие')
                    ->options(OrderItem::FULFILLMENT_AVAILABILITY_STATUSES)->required(),
                TextInput::make('purchase_price')->label(fn (Get $get): string => $get('fulfillment_route') === 'own_stock'
                    ? 'Входная цена 1С с НДС за единицу, BYN' : 'Входная цена за единицу, BYN')
                    ->readOnly(fn (Get $get): bool => $get('fulfillment_route') === 'own_stock')
                    ->numeric()->minValue(0)
                    ->visible(fn (Get $get): bool => in_array($get('fulfillment_route'), ['own_stock', 'supplier_purchase', 'direct_supplier'], true)),
                Textarea::make('note')->label('Комментарий')->rows(2)->maxLength(2000),
            ])
            ->action(function (array $data): void {
                $item = $this->record->items()->whereNull('fulfillment_confirmed_at')->findOrFail($data['order_item_id']);
                $own = $data['fulfillment_route'] === 'own_stock';
                $offers = $this->offersForRoute($item, $data['fulfillment_route']);
                $supplierId = $own
                    ? (app(OrderItemFulfillmentPicker::class)->defaults($item, $offers)['supplier_id'] ?? array_key_first($offers))
                    : ($data['supplier_id'] ?? null);
                if (! isset($offers[$supplierId])) {
                    throw ValidationException::withMessages([
                        $own ? 'fulfillment_route' : 'supplier_id' => $own
                            ? 'Для позиции не найден наш склад. Проверьте источник товара.'
                            : 'Выберите поставщика, у которого есть эта позиция.',
                    ]);
                }
                $supplier = Supplier::query()->where('is_active', true)->findOrFail($supplierId);
                $purchasePrice = ! $own && filled($data['purchase_price'] ?? null)
                    ? (float) $data['purchase_price'] : $offers[$supplierId]['price'];

                app(OrderItemFulfillmentManager::class)->confirm(
                    $item, $data['fulfillment_route'], $supplier, auth()->user(),
                    $data['note'] ?? null, $purchasePrice, $data['availability_status'],
                    useOwnStockSnapshot: false,
                );

                app(OrderAvailabilityConfirmation::class)->confirmIfAvailable($this->record, auth()->user());
                $this->record->refresh();
                if ($this->record->status === 'new') {
                    $this->record->transitionTo('checking', 'Начата проверка исполнения заказа.', $this->managerAttributes());
                }

                $this->reloadRecord();
                Notification::make()->success()->title('Исполнение позиции подтверждено')
                    ->body($this->record->workflowNextStep())->send();
            });
    }

    private function fulfillmentDefaults(?OrderItem $item): array
    {
        if (! $item) {
            return array_fill_keys(['fulfillment_route', 'supplier_id', 'availability_status', 'purchase_price', 'note'], null);
        }

        $picker = app(OrderItemFulfillmentPicker::class);

        return $picker->defaults($item, $picker->offers($item));
    }

    private function fulfillmentOffers(Get $get): array
    {
        return $this->offersForRoute($this->record->items->find((int) $get('order_item_id')), $get('fulfillment_route'));
    }

    private function offersForRoute(?OrderItem $item, ?string $route): array
    {
        if (! $item || $route === null) {
            return [];
        }

        $offers = app(OrderItemFulfillmentPicker::class)->offers($item);

        return array_filter($offers, fn (array $offer): bool => $offer['own'] === ($route === 'own_stock'));
    }

    private function fillFulfillmentOffer(Get $get, Set $set, int|string|null $supplierId): void
    {
        $item = $this->record->items->find((int) $get('order_item_id'));
        $offer = $this->fulfillmentOffers($get)[$supplierId] ?? null;
        $set('availability_status', $offer && $item && $offer['quantity'] >= $item->quantity ? 'available' : null);
        $set('purchase_price', $offer['price'] ?? null);
    }

    /** @return array<string, mixed> */
    private function managerAttributes(): array
    {
        $user = auth()->user();

        return [
            'manager_id' => $this->record->manager_id ?: $user?->id,
            'assigned_to' => $this->record->assigned_to ?: '@'.($user?->telegram_username ?: $user?->name),
        ];
    }

    private function createFinshopApplicationAction(): Action
    {
        $submission = app(FinshopOrderSubmission::class);
        $options = null;
        $loadOptions = static function () use (&$options): array {
            try {
                return $options ??= app(FinshopPortal::class)->submissionOptions();
            } catch (\DomainException) {
                return $options = ['categories' => [], 'days' => null, 'expiry' => null, 'vat' => null];
            }
        };

        return Action::make('createFinshopApplication')
            ->label(fn (): string => $this->record->finshop_submission_number ? 'Продолжить оформление рассрочки' : 'Оформить рассрочку')
            ->icon('heroicon-o-credit-card')
            ->color('primary')
            ->authorize(fn (): bool => OrderResource::canEdit($this->record))
            ->visible(fn (): bool => FinshopApplication::supports($this->record) && $this->record->finshopApplication === null
                && $this->record->payment_status === 'pending' && ! $this->record->archived_at
                && in_array($this->record->status, ['checking', 'confirmed', 'processing'], true))
            ->disabled(fn (): bool => $submission->blocker($this->record) !== null)
            ->tooltip(fn (): ?string => $submission->blocker($this->record))
            ->modalHeading('Оформить рассрочку Finshop')
            ->modalDescription(fn (): string => 'В Finshop будут переданы товары, ФИО, телефон и адрес. Телефон '
                .$this->record->customer_phone.' · Итого '.number_format((float) $this->record->total, 2, ',', ' ').' BYN.')
            ->modalSubmitActionLabel('Отправить заявку в Finshop')
            ->fillForm(function () use ($submission, $loadOptions): array {
                $order = $this->record->fresh(['items']);
                $options = $loadOptions();

                return [
                    'name' => $order->customer_name,
                    'address' => mb_substr(collect([$order->delivery_city, $order->delivery_address])->filter()->implode(', '), 0, 100),
                    'expiry' => $options['expiry'],
                    'signature' => $submission->signature($order),
                    'items' => $order->items->map(fn (OrderItem $item): array => [
                        'id' => $item->id, 'caption' => $item->product_name.' · '.$item->quantity.' шт.',
                        'vat' => $options['vat'], 'days' => $item->supply_delivery_days ?? $options['days'],
                    ])->all(),
                ];
            })
            ->schema(fn (): array => [
                Hidden::make('signature'),
                TextInput::make('name')->label('ФИО покупателя')->required()->minLength(5)->maxLength(100),
                TextInput::make('address')->label('Адрес доставки')->maxLength(100),
                TextInput::make('expiry')->label('Заявка действует, дней')->integer()->minValue(1)->maxValue(14)->required(),
                Repeater::make('items')->label('Товары')->addable(false)->deletable(false)->reorderable(false)
                    ->itemLabel(fn (array $state): ?string => $state['caption'] ?? null)
                    ->columns(2)->schema([
                        Hidden::make('id'),
                        Hidden::make('caption')->dehydrated(false),
                        Select::make('category')->label('Категория Finshop')->required()->searchable()
                            ->options(fn (): array => $loadOptions()['categories'])
                            ->helperText(fn (): ?string => $loadOptions()['categories'] === [] ? 'Справочник Finshop недоступен. Откройте форму позже.' : null),
                        Select::make('origin')->label('Происхождение')->required()->options(['BY' => 'Беларусь', 'other' => 'Другая страна']),
                        TextInput::make('vat')->label('НДС, %')->required()->numeric()->minValue(0)->maxValue(100),
                        TextInput::make('days')->label('Срок доставки, дней')->required()->integer()->minValue(0)->maxValue(90),
                    ]),
            ])
            ->action(function (array $data, Action $action) use ($submission): void {
                try {
                    $application = $submission->send($this->record, $data, auth()->id());
                } catch (\DomainException|\Illuminate\Contracts\Cache\LockTimeoutException $error) {
                    $this->reloadRecord();
                    Notification::make()->danger()->title($error instanceof \DomainException
                        ? $error->getMessage() : 'Заявка уже обрабатывается. Повторите проверку позже.')->send();
                    $action->halt();
                }
                $this->reloadRecord();
                Notification::make()->success()->title('Finshop №'.$application->number.' · '.$application->status)->send();
            });
    }

    private function reloadRecord(): void
    {
        $this->record->refresh()->load([
            'finshopApplication',
            'items.fulfillmentConfirmedBy',
            'items.fulfillmentSupplier',
            'statusHistory.user',
            'managerComments.user',
            'manager',
            'correctedBy',
            'procurementSentBy',
            'supplierOrderRequests.items',
            'supplierOrderRequests.mailDraft',
            'accountingRequests.mailThread',
            'accountingRequests.requestedBy',
            'accountingRequests.completedBy',
            'integrationDeliveries.source',
            'integrationDeliveries.queuedBy',
        ]);
    }

    /** @return array<string, string> */
    private function supplierRequestChoices(): array
    {
        return $this->record->items
            ->filter(fn (OrderItem $item): bool => in_array($item->fulfillment_route, ['supplier_purchase', 'direct_supplier'], true)
                && $item->fulfillment_supplier_id !== null)
            ->groupBy(fn (OrderItem $item): string => $item->fulfillment_supplier_id.'|'.$item->fulfillment_route)
            ->map(function ($items, string $key): string {
                /** @var OrderItem $first */
                $first = $items->first();

                return ($first->fulfillment_supplier_name ?: $first->fulfillmentSupplier?->name ?: 'Поставщик')
                    .' · '.(OrderItem::FULFILLMENT_ROUTES[$first->fulfillment_route] ?? $first->fulfillment_route)
                    .' · '.$items->count().' поз.';
            })
            ->all();
    }

    private function supplierEmailForRequestKey(string $key): ?string
    {
        [$supplierId] = explode('|', $key, 2);
        $supplier = $this->record->items
            ->firstWhere('fulfillment_supplier_id', (int) $supplierId)
            ?->fulfillmentSupplier;

        return $supplier?->contactEmailAddresses()[0] ?? null;
    }

    private function confirmAvailabilityBeforeShare(string $availabilityStatus, ?string $note = null): void
    {
        // Publishing an already reviewed mixed order must never turn waiting lines into "all reserved".
        if ($this->record->hasConfirmedFulfillmentForAllItems()) {
            if (in_array($this->record->status, ['new', 'checking', 'confirmed'], true)) {
                app(OrderAvailabilityConfirmation::class)->confirmAndNotify($this->record, auth()->user());
            }
            $this->reloadRecord();
            return;
        }
        $this->record->load('items.fulfillmentSupplier');

        $missing = $this->record->items->filter(function (OrderItem $item): bool {
            if (blank($item->fulfillment_route)) {
                return true;
            }

            return in_array($item->fulfillment_route, ['supplier_purchase', 'direct_supplier'], true)
                && $item->fulfillment_supplier_id === null;
        });

        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages([
                'availability_confirmation' => 'Сначала назначьте фактического поставщика и маршрут для: '
                    .$missing->pluck('product_name')->implode(', ').'.',
            ]);
        }

        foreach ($this->record->items as $item) {
            app(OrderItemFulfillmentManager::class)->confirm(
                $item,
                $item->fulfillment_route,
                $item->fulfillmentSupplier,
                auth()->user(),
                collect(['Подтверждено перед отправкой заказа.', $note])->filter()->implode(' '),
                $item->fulfillment_purchase_price !== null ? (float) $item->fulfillment_purchase_price : null,
                $availabilityStatus,
            );
        }

        $this->record->refresh()->load('items');
        app(OrderAvailabilityConfirmation::class)
            ->confirmAndNotify($this->record, auth()->user());

        $this->reloadRecord();
    }

    private function procurementEmailBody(string $portalUrl, ?string $note = null): string
    {
        $this->record->loadMissing(['items.fulfillmentSupplier', 'items.supplySupplier', 'items.supplierOrderRequestItem.request', 'manager']);
        $lines = [
            'Заказ '.$this->record->number.' передан в отдел закупок.',
            'Статус: '.(Order::STATUSES[$this->record->status] ?? $this->record->status).'.',
            'Ответственный: '.($this->record->manager?->name ?? $this->record->assigned_to ?? 'не назначен').'.',
            '',
            'Позиции:',
        ];

        foreach ($this->record->items as $item) {
            $supplier = $item->fulfillmentSupplier ?: $item->supplySupplier;
            $supplierName = $item->fulfillment_supplier_name ?: $supplier?->name ?: $item->supply_supplier_name ?: 'не определён';
            $purchasePrice = $item->fulfillment_purchase_price ?? $item->supply_purchase_price;
            $request = $item->supplierOrderRequestItem?->request;
            $status = $request?->statusLabel()
                ?? ($item->fulfillment_confirmed_at ? ($item->fulfillmentRouteLabel() ?: 'подтверждено') : 'ожидает решения');
            $lines[] = '• '.$item->product_name.' — '.$item->quantity.' шт. · '.$supplierName
                .' · вход '.($purchasePrice !== null ? number_format((float) $purchasePrice, 2, ',', ' ').' BYN' : 'не указан')
                .' · '.$status;
        }

        if (filled($note)) {
            $lines[] = '';
            $lines[] = 'Комментарий: '.trim((string) $note);
        }

        $lines[] = '';
        $lines[] = 'Онлайн-заказ со всеми позициями, ценами, поставщиками, остатками и статусами:';
        $lines[] = $portalUrl;
        $lines[] = 'Ссылка открывается сразу и не привязана к email — её можно переслать ответственному сотруднику.';

        return implode("\n", $lines);
    }

    private function accountingSuggestedAmount(): ?float
    {
        $amount = $this->record->items->sum(function (OrderItem $item): float {
            $price = $item->fulfillment_purchase_price ?? $item->supply_purchase_price;

            return $price !== null ? (float) $price * (int) $item->quantity : 0;
        });

        return $amount > 0 ? round($amount, 2) : null;
    }

    /** @param array<string, mixed> $data */
    private function accountingEmailBody(array $data): string
    {
        $suppliers = $this->record->items
            ->map(fn (OrderItem $item): ?string => $item->fulfillment_supplier_name ?: $item->supply_supplier_name)
            ->filter()->unique()->implode(', ');

        return collect([
            'Просим оплатить документ поставщика по заказу '.$this->record->number.'.',
            $suppliers !== '' ? 'Поставщик: '.$suppliers.'.' : null,
            filled($data['amount'] ?? null) ? 'Сумма: '.number_format((float) $data['amount'], 2, ',', ' ').' BYN.' : null,
            filled($data['due_date'] ?? null) ? 'Желаемый срок оплаты: '.date('d.m.Y', strtotime((string) $data['due_date'])).'.' : null,
            '',
            filled($data['comment'] ?? null) ? 'Комментарий: '.trim((string) $data['comment']) : null,
            'Документ для оплаты приложен к письму.',
        ])->filter(fn ($line): bool => $line !== null)->implode("\n");
    }

    private function orderPortalIsComplete(): bool
    {
        return $this->record->status === 'completed'
            || $this->record->status === 'cancelled'
            || ($this->record->status === 'delivered' && $this->record->payment_status === 'paid');
    }
}
