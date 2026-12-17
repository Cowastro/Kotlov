<?php

namespace App\Services\Integrations\OneCBridge;

use App\Filament\Resources\OneCAgentTasks\OneCAgentTaskResource;
use App\Models\CommercialDocument;
use App\Models\OneCAgentTask;
use App\Models\OneCPriceBatch;
use App\Models\OneCSupplierOrder;
use App\Models\Order;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Read-only: asks 1C whether the documents the agent created are posted or marked for deletion, so the site
 * shows what the accountant did. Uses the read answers of ODataReadTaskHandler.
 */
class DocumentStatusTaskHandler implements OneCAgentTaskHandler
{
    public const TYPE = 'doc_status';

    /** Keys per request: the OData filter goes in the URL, IIS takes 2 KB of query by default. */
    private const CHUNK = 15;

    /** Documents older than this are not asked about any more. */
    private const DAYS = 60;

    public function __construct(
        private readonly OneCAgentTasks $tasks,
        private readonly ODataReadTaskHandler $reads,
    ) {}

    public function label(): string
    {
        return 'Статусы документов';
    }

    public function enqueueDocumentsCheck(Order $order, User $user): ?OneCAgentTask
    {
        return DB::transaction(function () use ($order, $user): ?OneCAgentTask {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($active = $this->tasks->activeFor($order, self::TYPE)) {
                return $active;
            }
            $queries = [];
            if ($order->onec_order_guid) {
                $queries['orders_1'] = ODataReadTaskHandler::path('Document_ЗаказКлиента',
                    ['$filter' => "Ref_Key eq guid'".$order->onec_order_guid."'"]);
            }
            foreach (OneCSupplierOrder::query()->where('order_id', $order->id)->whereNotNull('onec_order_guid')->get() as $document) {
                $queries['supplier_orders_'.$document->id] = ODataReadTaskHandler::path(OneCSupplierOrderExport::ENTITY,
                    ['$filter' => "Ref_Key eq guid'".$document->onec_order_guid."'"]);
            }

            $queries += app(OneCOrderStates::class)->forOrder($order);
            $queries += app(OneCSupplierOrderStates::class)->queries($order);

            return $queries === [] ? null : $this->tasks->enqueue(self::TYPE, $order,
                'Проверить проведение по заказу '.$order->number, $user, ['queries' => $queries, 'interactive' => true]);
        });
    }

    /** Explicit employee check must also work for an older linked document. Read only. */
    public function enqueueOrderCheck(Order $order, ?User $user): ?OneCAgentTask
    {
        if (blank($order->onec_order_guid) || $order->onec_deleted) {
            return null;
        }
        try {
            return $this->tasks->enqueue(self::TYPE, null, 'Проверить проведение '.$order->onec_order_number, $user, [
                'queries' => ['orders_1' => ODataReadTaskHandler::path('Document_ЗаказКлиента', [
                    '$filter' => "Ref_Key eq guid'".$order->onec_order_guid."'",
                ])] + app(OneCOrderStates::class)->forOrder($order),
            ]);
        } catch (DomainException) {
            return null;
        }
    }

    /** Null when nothing waits for the accountant or a check is already queued. */
    public function enqueueCheck(?User $user): ?OneCAgentTask
    {
        $keys = OneCPriceBatch::query()->where('status', OneCPriceBatch::CREATED)->whereNotNull('onec_document_key')
            ->where(fn ($q) => $q->whereNull('onec_posted')->orWhere('onec_posted', false))
            ->where('onec_deleted', false)->where('finished_at', '>', now()->subDays(self::DAYS))
            ->orderBy('id')->pluck('onec_document_key')->unique()->values();
        // Orders until 1C closes them: the manager moves them through «К обеспечению», «К выполнению»…
        $orders = Order::query()->whereNotNull('onec_order_guid')->where(fn ($q) => $q->whereNotNull('onec_profile_id')->orWhereNotNull('onec_checked_at'))->where('onec_deleted', false)
            ->where(fn ($q) => $q->whereNull('onec_doc_status')->orWhere('onec_doc_status', '!=', 'Закрыт')
                ->orWhereNotIn('status', ['delivered', 'completed', 'cancelled']))
            ->where('onec_exported_at', '>', now()->subDays(self::DAYS))->orderBy('id')->pluck('onec_order_guid')->unique()->values();
        $supplierOrders = OneCSupplierOrder::query()->whereNotNull('onec_order_guid')->where('onec_deleted', false)
            ->where(fn ($q) => $q->whereNull('onec_posted')->orWhere('onec_posted', false)
                ->orWhereHas('order', fn ($order) => $order->whereIn('status', ['confirmed', 'processing'])->whereNull('archived_at')))
            ->where('created_at', '>', now()->subDays(self::DAYS))
            ->orderBy('id')->pluck('onec_order_guid')->unique()->values();
        // The state of linked orders as 1C lists it (with payment): the stage and «Оплачен» follow it.
        $states = app(OneCOrderStates::class)->queries();
        $supplierStates = app(OneCSupplierOrderStates::class)->queries();
        $invoices = CommercialDocument::query()->whereNotNull('onec_invoice_guid')
            ->where('onec_invoice_exported_at', '>', now()->subDays(self::DAYS))->orderBy('id')->pluck('onec_invoice_guid')->unique()->values();
        if ($keys->isEmpty() && $orders->isEmpty() && $supplierOrders->isEmpty() && $invoices->isEmpty() && $states === [] && $supplierStates === []) {
            return null;
        }
        $queries = [];
        $filter = fn ($chunk): string => $chunk->map(fn (string $key): string => "Ref_Key eq guid'".$key."'")->implode(' or ');
        foreach ($keys->chunk(self::CHUNK)->values() as $i => $chunk) {
            $queries['prices_'.($i + 1)] = ODataReadTaskHandler::path('Document_УстановкаЦенНоменклатуры',
                ['$filter' => $filter($chunk), '$select' => 'Ref_Key,Number,Posted,DeletionMark']);
        }
        foreach ($orders->chunk(self::CHUNK)->values() as $i => $chunk) {
            $queries['orders_'.($i + 1)] = ODataReadTaskHandler::path('Document_ЗаказКлиента',
                ['$filter' => $filter($chunk)]); // whole orders: the lines tell a closed order from a cancelled one
        }
        foreach ($supplierOrders->chunk(self::CHUNK)->values() as $i => $chunk) {
            $queries['supplier_orders_'.($i + 1)] = ODataReadTaskHandler::path(OneCSupplierOrderExport::ENTITY,
                ['$filter' => $filter($chunk)]);
        }
        $queries += $states + $supplierStates + OneCInvoiceSync::stateQueries($invoices) + InvoiceAvailability::queries($invoices);
        foreach ($invoices->chunk(self::CHUNK)->values() as $i => $chunk) {
            $queries['invoices_'.($i + 1)] = ODataReadTaskHandler::path('Document_ЗаказКлиента', ['$filter' => $filter($chunk)]);
        }
        try {
            return $this->tasks->enqueue(self::TYPE, null, 'Проверить документы в 1С: '.($keys->count() + $orders->count() + $supplierOrders->count() + $invoices->count()).($states ? ', состояния: '.count($states) : ''), $user, ['queries' => $queries]);
        } catch (DomainException) {
            return null;
        }
    }

    public function lines(OneCAgentTask $task): array
    {
        return $this->reads->lines($task);
    }

    public function claimed(OneCAgentTask $task): void {}

    public function finished(OneCAgentTask $task, array $result): ?string
    {
        if (! $result['ok']) {
            return null;
        }
        $task->refresh();
        $checked = 0;
        $posted = 0;
        $moved = 0;
        $paid = 0;
        $coverage = InvoiceAvailability::read($task);
        $invoiceStates = [];
        foreach (array_keys($task->payload['queries'] ?? []) as $query) {
            if (str_starts_with($query, 'invoice_states_')) {
                $part = ODataReadTaskHandler::part($task, $query);
                if ($part['code'] === 200) {
                    $invoiceStates = array_merge($invoiceStates, $part['json']['value'] ?? []);
                }
            }
        }
        $stateRows = [];
        $supplierStateRows = [];
        $checkedOrders = [];
        $cancelledKeys = [];
        $observedAt = $task->picked_at ?? $task->created_at;
        foreach (array_keys((array) data_get($task->payload, 'queries', [])) as $name) {
            if (str_starts_with($name, 'availability_')) {
                continue;
            }
            $part = ODataReadTaskHandler::part($task, $name);
            if (str_starts_with($name, 'invoice_states_')) {
                continue;
            }
            if (str_starts_with($name, 'supplier_states_')) {
                $supplierStateRows = array_merge($supplierStateRows, $part['code'] === 200 ? (array) data_get($part['json'], 'value', []) : []);

                continue;
            }
            if (str_starts_with($name, 'states_')) {
                // applied after the orders: their posting and status come first
                $stateRows = array_merge($stateRows, $part['code'] === 200 ? (array) data_get($part['json'], 'value', []) : []);

                continue;
            }
            foreach ($part['code'] === 200 ? (array) data_get($part['json'], 'value', []) : [] as $row) {
                if (str_starts_with($name, 'invoices_')) {
                    $checked += app(OneCInvoiceSync::class)->apply($row, $observedAt, $invoiceStates, $coverage[strtolower($row['Ref_Key'] ?? '')] ?? null) ? 1 : 0;
                    $posted += ($row['Posted'] ?? false) ? 1 : 0;

                    continue;
                }
                $key = strtolower((string) ($row['Ref_Key'] ?? ''));
                if (str_starts_with($name, 'supplier_orders_')) {
                    $record = $key !== '' ? OneCSupplierOrder::query()->where('onec_order_guid', $key)->first() : null;
                    if ($record && ! $record->onec_checked_at?->gt($observedAt)) {
                        $checked++;
                        $posted += ($row['Posted'] ?? false) ? 1 : 0;
                        $record->forceFill(['status' => OneCSupplierOrder::CREATED, 'onec_posted' => (bool) ($row['Posted'] ?? false), 'onec_deleted' => (bool) ($row['DeletionMark'] ?? false),
                            'onec_doc_status' => ($row['Статус'] ?? '') ?: $record->onec_doc_status, 'onec_checked_at' => $observedAt,
                            'onec_verified_goods' => self::supplierGoods($record, $row),
                            'onec_order_number' => ($row['Number'] ?? '') ?: $record->onec_order_number])->save();
                        OneCAgentTask::query()->where('type', SupplierOrderTaskHandler::TYPE)->where('subject_type', $record->getMorphClass())
                            ->where('subject_id', $record->id)->where('status', OneCAgentTask::DONE)
                            ->update(['summary' => SupplierOrderTaskHandler::summary($record)]);
                    }

                    continue;
                }
                if (str_starts_with($name, 'orders_')) {
                    $order = $key !== '' ? Order::query()->where('onec_order_guid', $key)->first() : null;
                    if ($order && ! $order->onec_checked_at?->gt($observedAt)) {
                        $checked++;
                        $posted += ($row['Posted'] ?? false) ? 1 : 0;
                        $order->forceFill(['onec_posted' => (bool) ($row['Posted'] ?? false), 'onec_deleted' => (bool) ($row['DeletionMark'] ?? false),
                            'onec_doc_status' => ($row['Статус'] ?? '') ?: $order->onec_doc_status, 'onec_checked_at' => $observedAt,
                            'onec_order_number' => ($row['Number'] ?? '') ?: $order->onec_order_number])->save();
                        OneCAgentTask::query()->where('type', OrderTaskHandler::TYPE)->where('subject_type', $order->getMorphClass())
                            ->where('subject_id', $order->id)->where('status', OneCAgentTask::DONE)
                            ->update(['summary' => OrderTaskHandler::summary($order)]);
                        $lines = collect((array) ($row['Товары'] ?? []));
                        $checkedOrders[$key] = $order;
                        if ($lines->isNotEmpty() && $lines->every(fn ($l): bool => (bool) ($l['Отменено'] ?? false))) {
                            $cancelledKeys[] = $key;
                        }
                    }

                    continue;
                }
                $batch = $key !== '' ? OneCPriceBatch::query()->where('onec_document_key', $key)->first() : null;
                if (! $batch) {
                    continue;
                }
                $checked++;
                $posted += ($row['Posted'] ?? false) ? 1 : 0;
                $batch->forceFill(['onec_posted' => (bool) ($row['Posted'] ?? false), 'onec_deleted' => (bool) ($row['DeletionMark'] ?? false),
                    'onec_checked_at' => now(), 'onec_document_number' => ($row['Number'] ?? '') ?: $batch->onec_document_number])->save();
                OneCAgentTask::query()->where('type', PriceBatchTaskHandler::TYPE)->where('subject_type', $batch->getMorphClass())
                    ->where('subject_id', $batch->id)->where('status', OneCAgentTask::DONE)
                    ->update(['summary' => PriceBatchTaskHandler::documentSummary($batch)]);
            }
        }

        // Apply the current register first: the previous ready state must not ship an order
        // before this same response says it is still waiting for supply.
        app(OneCSupplierOrderStates::class)->apply($supplierStateRows, $observedAt);
        [$paid, $byState] = app(OneCOrderStates::class)->apply($stateRows, $observedAt, $cancelledKeys);
        $moved += $byState;
        foreach ($checkedOrders as $key => $order) {
            $moved += app(OneCOrderStages::class)->apply($order, in_array($key, $cancelledKeys, true)) ? 1 : 0;
            app(OneCPostingReminder::class)->sync($order->fresh());
        }

        return 'Проверено '.$checked.', проведено '.$posted.($moved ? ', этапов заказов обновлено: '.$moved : '').($paid ? ', оплачено по 1С: '.$paid : '');
    }

    private static function supplierGoods(OneCSupplierOrder $record, array $row): ?array
    {
        if (! ($row['Posted'] ?? false) || ($row['DeletionMark'] ?? false) || ! is_array($row['Товары'] ?? null)) {
            return null;
        }
        if (strtolower((string) ($row['Контрагент_Key'] ?? '')) !== strtolower((string) $record->counterparty_key)
            || in_array($row['Статус'] ?? null, ['Отменен', 'Отменён', 'Отменено'], true)) {
            return [];
        }

        return collect($row['Товары'])->filter(fn (array $line): bool => filled($line['Номенклатура_Key'] ?? null)
            && ! ($line['Отменено'] ?? false) && (float) ($line['Количество'] ?? 0) > 0)
            ->groupBy(fn (array $line): string => strtolower($line['Номенклатура_Key'].'|'.(($line['Характеристика_Key'] ?? '') ?: OneCReferences::ZERO)))
            ->map(fn ($lines): float => (float) $lines->sum('Количество'))->all();
    }

    public function requeued(OneCAgentTask $task): void
    {
        $this->reads->requeued($task);
    }

    public function cancelled(OneCAgentTask $task): void {}

    public function url(OneCAgentTask $task): ?string
    {
        return OneCAgentTaskResource::getUrl('view', ['record' => $task]);
    }
}
