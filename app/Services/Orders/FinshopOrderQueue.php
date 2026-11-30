<?php

namespace App\Services\Orders;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;

final class FinshopOrderQueue
{
    private const CHECKING_GOODS = ['new', 'checking', 'confirmed', 'processing'];

    private const NEGATIVE_STATUSES = ['Отклонена', 'Отменена', 'Аннулирована'];

    public static function status(Order $order): string
    {
        return $order->finshopApplication?->status ?? match (true) {
            $order->finshop_send_attempted_at !== null => 'Отправка проверяется',
            $order->finshop_submission_number !== null => 'Черновик',
            default => 'Без заявки',
        };
    }

    public static function statusColor(Order $order): string
    {
        $application = $order->finshopApplication;

        return match (true) {
            in_array($application?->status, self::NEGATIVE_STATUSES, true) => 'danger',
            filled($application?->sync_error) || self::amountChanged($order) => 'warning',
            $application === null => 'gray',
            default => 'info',
        };
    }

    public static function needsGoodsCheck(Order $order): bool
    {
        return $order->usesGuidedFulfillment() && $order->needsFulfillmentConfirmation();
    }

    public static function amountChanged(Order $order): bool
    {
        $application = $order->finshopApplication;

        return $application !== null && abs((float) $application->amount - (float) $order->total) >= 0.005;
    }

    public static function next(Order $order): string
    {
        $application = $order->finshopApplication;

        return match (true) {
            $order->archived_at !== null || in_array($order->status, ['cancelled', 'completed', 'delivered'], true) => 'Заказ закрыт',
            $order->payment_status === 'paid' => 'Оплата подтверждена',
            self::amountChanged($order) => 'Сверить сумму заявки',
            in_array($application?->status, self::NEGATIVE_STATUSES, true) => 'Уточнить способ оплаты',
            filled($application?->sync_error) => 'Проверить синхронизацию',
            self::needsGoodsCheck($order) => 'Проверить товар',
            $application === null && filled($order->finshop_submission_number) => 'Проверить отправку заявки',
            $application === null => 'Оформить или привязать заявку',
            $application->hasPositiveStatus() => 'Сверить условия выдачи',
            default => 'Ждём результат Finshop',
        };
    }

    public static function orderUrl(Order $order): string
    {
        $url = OrderResource::getUrl('view', ['record' => $order]);

        return self::next($order) === 'Проверить товар'
            ? OrderResource::getUrl('view', ['record' => $order, 'next-step' => 'fulfillment']).'#order-items'
            : $url.'#order-finshop';
    }

    public static function attention(Builder $query): Builder
    {
        return $query->operationallyActive()->where('payment_status', 'pending')->where(fn (Builder $q): Builder => $q
            ->whereDoesntHave('finshopApplication')
            ->orWhereHas('finshopApplication', fn (Builder $applications): Builder => $applications->where(
                fn (Builder $issue): Builder => $issue->whereNotNull('sync_error')
                    ->orWhereIn('status', self::NEGATIVE_STATUSES)
                    ->orWhereColumn('finshop_applications.amount', '!=', 'orders.total'),
            ))
            ->orWhere(fn (Builder $goods): Builder => $goods->whereIn('status', self::CHECKING_GOODS)
                ->where('number', 'not like', 'DBY-%')
                ->whereHas('items', fn (Builder $items): Builder => $items->whereNull('fulfillment_confirmed_at'))));
    }
}
