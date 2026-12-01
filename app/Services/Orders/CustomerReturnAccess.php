<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\User;
use App\Services\Telephony\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerReturnAccess
{
    public function phone(?string $value): ?string
    {
        return PhoneNumber::normalize(PhoneNumber::format($value));
    }

    public function proof(Order $order, string $method): string
    {
        $contact = $method === 'phone' ? $this->phone($order->customer_phone) : $order->customer_email;

        return hash_hmac('sha256', implode('|', [$method, $order->id, $contact, $order->evropochta_tracking_number]), config('app.key'));
    }

    public function rememberPhone(Request $request, Order $order): void
    {
        $request->session()->put('customer_return_phone.'.$order->id, [
            'proof' => $this->proof($order, 'phone'),
            'expires_at' => now()->addMinutes(30)->timestamp,
        ]);
    }

    public function hasVerifiedPhone(Request $request, Order $order): bool
    {
        $data = $request->session()->get('customer_return_phone.'.$order->id, []);

        return ($data['expires_at'] ?? 0) >= now()->timestamp
            && hash_equals($this->proof($order, 'phone'), (string) ($data['proof'] ?? ''));
    }

    public function linkVerifiedGuestOrders(Request $request, User $user): array
    {
        $phone = $this->phone($user->phone);
        $verifiedOrders = $request->session()->get('customer_return_phone', []);
        if (! $phone || ! $user->phone_verified_at || $user->isManager() || $verifiedOrders === []) {
            return [];
        }

        $linked = [];
        foreach (array_keys($verifiedOrders) as $orderId) {
            $number = DB::transaction(function () use ($request, $orderId, $user, $phone): ?string {
                $order = Order::query()->whereNull('user_id')->lockForUpdate()->find($orderId);
                if (! $order || ! OrderReturn::allowsRequest($order) || $this->phone($order->customer_phone) !== $phone
                    || ! $this->hasVerifiedPhone($request, $order)) {
                    return null;
                }

                $order->update(['user_id' => $user->id]);

                return $order->number;
            });
            if ($number !== null) {
                $linked[] = $number;
            }
        }

        return $linked;
    }
}
