<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Concerns\HasOrdersNavigation;
use App\Filament\Resources\Orders\Actions\ImportOneCOrderAction;
use App\Filament\Resources\Orders\Actions\QuickOrderAction;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\OneCAgentTask;
use App\Models\Order;
use App\Models\SupplierOrderRequest;
use App\Services\Integrations\OneCBridge\OrderTaskHandler;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Database\Eloquent\Builder;

class ListOrders extends ListRecords
{
    use HasOrdersNavigation;

    private const WORK_TABS = ['work_queue', 'control_today', 'control_overdue', 'control_missing', 'attention', 'stale_follow_up', 'my', 'unassigned', 'all', 'finished', 'returns'];

    protected static string $resource = OrderResource::class;

    public function getDefaultActiveTab(): string|int|null
    {
        return 'work_queue';
    }

    public function getMaxContentWidth(): Width|string|null
    {
        return Width::Full;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.resources.orders.queue-navigation')
                ->viewData(fn (): array => ['tabs' => $this->getCachedTabs(), 'workTabs' => self::WORK_TABS]),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
            EmbeddedTable::make(),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
        ]);
    }

    public function selectOrderTab(string $tab): void
    {
        if (! isset($this->getCachedTabs()[$tab])) {
            return;
        }

        $this->activeTab = $tab;
        $this->updatedActiveTab();
    }

    protected function getHeaderActions(): array
    {
        return [
            QuickOrderAction::make(),
            ImportOneCOrderAction::make(),
            \Filament\Actions\Action::make('productLabels')->label('Этикетки из 1С')->icon('heroicon-o-printer')
                ->url(\App\Filament\Pages\ProductLabels::getUrl()),
            CreateAction::make(),
        ];
    }

    private function attentionQueue(Builder $query): Builder
    {
        return $query->operationallyActive()->where(fn (Builder $attention): Builder => $attention
            ->where(fn (Builder $problems): Builder => $problems->withOperationalProblem('needs_attention'))
            ->orWhere(fn (Builder $supplier): Builder => $supplier->whereIn('status', ['confirmed', 'processing'])
                ->whereHas('supplierOrderRequests', fn (Builder $requests): Builder => $requests
                    ->where('status', 'sent')->whereIn('transfer_mode', SupplierOrderRequest::REPLY_MODES)))
            ->orWhereHas('latestOnecOrderTask', fn (Builder $task): Builder => $task
                ->where('status', OneCAgentTask::FAILED)
                ->where(fn (Builder $current): Builder => $current->where('type', '!=', OrderTaskHandler::TYPE)
                    ->orWhereNull('orders.onec_order_guid')->orWhere('orders.onec_order_guid', '')
                    ->orWhere('orders.onec_deleted', true)))
            ->orWhere(fn (Builder $delivery): Builder => \App\Services\Orders\OrderCarrierAttention::query($delivery)));
    }

    public function getTabs(): array
    {
        $colors = [
            'new' => 'info',
            'checking' => 'warning',
            'confirmed' => 'success',
            'processing' => 'warning',
            'shipped' => 'primary',
            'delivered' => 'success',
            'completed' => 'success',
            'cancelled' => 'danger',
        ];

        $workQueueCount = $this->ordersQuery()->operationallyActive()->count();
        $unassigned = $this->ordersQuery()->operationallyActive()->withoutResponsible()->count();
        $myCount = $this->ordersQuery()->where('manager_id', auth()->id())->count();
        $attentionCount = $this->attentionQueue($this->ordersQuery())->count();
        $missingPriceCount = $this->ordersQuery()->operationallyActive()->withOperationalProblem('missing_price')->count();
        $missingSupplierCount = $this->ordersQuery()->operationallyActive()->withOperationalProblem('missing_supplier')->count();
        $marginRiskCount = $this->ordersQuery()
            ->operationallyActive()
            ->where(fn (Builder $query): Builder => $query
                ->withOperationalProblem('negative_margin')
                ->orWhere(fn (Builder $part): Builder => $part->withOperationalProblem('low_margin')))
            ->count();
        $archivedCount = $this->ordersQuery()->archived()->count();

        $tabs = [
            'control_today' => Tab::make('Контроль сегодня')
                ->icon('heroicon-o-calendar-days')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->dealControl('today')->orderBy('deal_control_at'))
                ->badge($this->ordersQuery()->dealControl('today')->count() ?: null)
                ->badgeColor('warning'),
            'control_overdue' => Tab::make('Просрочено')
                ->icon('heroicon-o-clock')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->dealControl('overdue')->orderBy('deal_control_at'))
                ->badge($this->ordersQuery()->dealControl('overdue')->count() ?: null)
                ->badgeColor('danger'),
            'control_missing' => Tab::make('Без следующего шага')
                ->icon('heroicon-o-pencil-square')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->dealControl('unscheduled'))
                ->badge($this->ordersQuery()->dealControl('unscheduled')->count() ?: null)
                ->badgeColor('warning'),
            'work_queue' => Tab::make('В работе')
                ->icon('heroicon-o-briefcase')
                ->modifyQueryUsing(fn (Builder $query) => $query->operationallyActive())
                ->badge($workQueueCount ?: null)
                ->badgeColor('info'),

            'attention' => Tab::make('Нужна реакция')
                ->icon('heroicon-o-exclamation-triangle')
                ->modifyQueryUsing(fn (Builder $query): Builder => $this->attentionQueue($query))
                ->badge($attentionCount ?: null)
                ->badgeColor('danger'),

            'stale_follow_up' => Tab::make('Зависшие заказы')
                ->icon('heroicon-o-clock')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->staleFollowUp()->orderBy('orders.created_at'))
                ->badge($this->ordersQuery()->staleFollowUp()->count() ?: null)
                ->badgeColor('danger'),

            'archived' => Tab::make('Архив / неактуальные')
                ->icon('heroicon-o-archive-box-arrow-down')
                ->modifyQueryUsing(fn (Builder $query) => $query->archived())
                ->badge($archivedCount ?: null)
                ->badgeColor('gray'),

            'missing_price' => Tab::make('Без входной цены')
                ->icon('heroicon-o-banknotes')
                ->modifyQueryUsing(fn (Builder $query) => $query->operationallyActive()->withOperationalProblem('missing_price'))
                ->badge($missingPriceCount ?: null)
                ->badgeColor('danger'),

            'missing_supplier' => Tab::make('Без поставщика')
                ->icon('heroicon-o-truck')
                ->modifyQueryUsing(fn (Builder $query) => $query->operationallyActive()->withOperationalProblem('missing_supplier'))
                ->badge($missingSupplierCount ?: null)
                ->badgeColor('danger'),

            'margin_risk' => Tab::make('Маржа под риском')
                ->icon('heroicon-o-chart-bar')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->operationallyActive()
                    ->where(fn (Builder $part): Builder => $part
                        ->withOperationalProblem('negative_margin')
                        ->orWhere(fn (Builder $lowMargin): Builder => $lowMargin->withOperationalProblem('low_margin'))))
                ->badge($marginRiskCount ?: null)
                ->badgeColor('warning'),

            'my' => Tab::make('Мои заказы')
                ->icon('heroicon-o-user')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('manager_id', auth()->id()))
                ->badge($myCount ?: null)
                ->badgeColor('info'),

            'unassigned' => Tab::make('Без ответственного')
                ->icon('heroicon-o-user-minus')
                ->modifyQueryUsing(fn (Builder $query) => $query->operationallyActive()->withoutResponsible())
                ->badge($unassigned ?: null)
                ->badgeColor('danger'),

            'all' => Tab::make('Все заказы')
                ->badge($this->ordersQuery()->count()),

            'finished' => Tab::make('Завершённые')
                ->icon('heroicon-o-check-circle')
                ->modifyQueryUsing(fn (Builder $query): Builder => $this->completedDeals($query))
                ->badge($this->completedDeals($this->ordersQuery())->count())
                ->badgeColor('success'),

            'returns' => Tab::make('Возвраты')
                ->icon('heroicon-o-arrow-uturn-left')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereHas('customerReturns'))
                ->badge($this->ordersQuery()->whereHas('customerReturns', fn (Builder $query) => $query
                    ->whereIn('status', \App\Models\OrderReturn::ACTIVE))->count() ?: null)
                ->badgeColor('warning'),
        ];

        $statusCounts = $this->ordersQuery()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        foreach (Order::STATUSES as $key => $label) {
            $tabs[$key] = Tab::make($label)
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', $key))
                ->badge($statusCounts[$key] ?? null)
                ->badgeColor($colors[$key] ?? 'gray');
        }

        return $tabs;
    }

    protected function ordersQuery(): Builder
    {
        return static::getResource()::getEloquentQuery();
    }

    private function completedDeals(Builder $query): Builder
    {
        return $query->whereIn('status', ['delivered', 'completed']);
    }
}
