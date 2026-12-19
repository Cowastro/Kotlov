<?php

namespace App\Services\Crm;

use App\Filament\Resources\CrmMailThreads\CrmMailThreadResource;
use App\Models\CrmMailThread;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class OrderCustomerHistory
{
    public function inspect(Order $order, ?User $actor): array
    {
        $context = app(ContactRequestContext::class);
        $result = ['allowed' => false, 'requests' => ['entries' => [], 'more' => false], 'mail' => ['entries' => [], 'more' => false]];
        if (! $context->canReadOrder($order, $actor)) {
            return $result;
        }
        $result['allowed'] = true;
        $result['requests'] = $context->requestsForOrder($order, $actor);
        if (! CrmMailThreadResource::canViewAny()) {
            return $result;
        }
        $email = filter_var(trim((string) $order->customer_email), FILTER_VALIDATE_EMAIL)
            ? mb_strtolower(trim($order->customer_email)) : null;
        $documentThreadId = $order->commercial_document_id ? $order->commercialDocument()->value('crm_mail_thread_id') : null;
        $explicit = fn (Builder $q) => $q->where('order_id', $order->id)
            ->orWhereHas('supplierOrderRequest', fn (Builder $q) => $q->where('order_id', $order->id))
            ->when($documentThreadId, fn (Builder $q) => $q->orWhereKey($documentThreadId));
        $explicitIds = CrmMailThread::query()->visibleTo($actor)->where('status', '!=', 'spam')->where($explicit)->pluck('id');
        $threads = CrmMailThread::query()->visibleTo($actor)->where('status', '!=', 'spam')
            ->where(function (Builder $q) use ($explicitIds, $email): void {
                $q->whereIn('id', $explicitIds);
                if ($email) {
                    $q->orWhereRaw('LOWER(TRIM(participant_email)) = ?', [$email]);
                }
            })->with('supplierOrderRequest:id,order_id')
            ->when($explicitIds->isNotEmpty(), fn (Builder $q) => $q->orderByRaw(
                'CASE WHEN id IN ('.implode(',', array_fill(0, $explicitIds->count(), '?')).') THEN 0 ELSE 1 END', $explicitIds->all()))
            ->latest('last_message_at')->latest('id')->lazy(100)
            ->filter(fn ($thread) => CrmMailThreadResource::canView($thread))
            ->take(21)->values();
        $result['mail'] = ['more' => $threads->count() > 20, 'entries' => $threads->take(20)->map(function ($thread) use ($order, $documentThreadId): array {
            $direct = (int) $thread->order_id === (int) $order->id;
            $supplier = (int) $thread->supplierOrderRequest?->order_id === (int) $order->id;
            $document = $documentThreadId && (int) $thread->id === (int) $documentThreadId;

            return ['id' => $thread->id, 'label' => 'Почта №'.$thread->id.' · '.($thread->subject ?: 'Без темы'),
                'date' => ($thread->last_message_at ?? $thread->created_at)?->timezone('Europe/Minsk')->format('d.m.Y H:i'),
                'status' => CrmMailThread::STATUSES[$thread->status] ?? $thread->status,
                'explicit' => $direct || $supplier || $document,
                'other_order' => (filled($thread->order_id) && ! $direct)
                    || ($thread->supplierOrderRequest && ! $supplier),
                'basis' => $direct ? 'Привязано к заказу' : ($supplier ? 'По запросу поставщику' : ($document ? 'Через КП заказа' : 'Совпадение по email')),
                'url' => CrmMailThreadResource::getUrl('view', ['record' => $thread], panel: 'admin')];
        })->all()];

        return $result;
    }
}
