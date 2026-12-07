<?php

namespace App\Services\Telephony;

use App\Models\Order;
use App\Models\TelephonyCall;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class OrderCallHistory
{
    /** @return Builder<TelephonyCall> */
    public function query(Order $order): Builder
    {
        $variants = PhoneNumber::databaseVariants($order->customer_phone);

        return TelephonyCall::query()
            ->when(
                $variants !== [],
                fn (Builder $query): Builder => $query->whereIn(
                    DB::raw($this->digitsExpression('customer_phone')),
                    $variants,
                ),
                fn (Builder $query): Builder => $query->whereRaw('1 = 0'),
            );
    }

    /** @return Collection<int, TelephonyCall> */
    public function calls(Order $order): Collection
    {
        return $this->query($order)
            ->with(['assignedUser', 'handledByUser', 'order'])
            ->latest('started_at')
            ->latest('id')
            ->get();
    }

    public function attachUnassigned(Order $order): int
    {
        if (blank($order->customer_phone)) {
            return 0;
        }

        return $this->query($order)
            ->whereNull('order_id')
            ->update(['order_id' => $order->getKey()]);
    }

    private function digitsExpression(string $column): string
    {
        return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$column}, '+', ''), ' ', ''), '-', ''), '(', ''), ')', '')";
    }
}
