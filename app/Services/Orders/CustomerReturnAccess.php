<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\User;
use App\Services\Telephony\PhoneNumber;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

class CustomerReturnAccess
{
    public function canShare(Order $order): bool
    {
        return OrderReturn::allowsRequest($order) && filled($order->evropochta_tracking_number);
    }

    public function managerLink(Order $order, ?CarbonInterface $expiresAt = null): string
    {
        abort_unless($this->canShare($order), 404);
        $path = URL::temporarySignedRoute('customer-returns.guest', $expiresAt ?? now()->addDay(), [
            'order' => $order->id, 'method' => 'manager', 'proof' => $this->proof($order, 'manager'),
        ], absolute: false);

        return rtrim(config('app.url'), '/').$path;
    }

    public function shortManagerLink(Order $order): string
    {
        abort_unless($this->canShare($order), 404);
        $data = pack('NN', $order->id, now()->addDay()->timestamp);
        $token = strtr(base64_encode($data.$this->shortSignature($order, $data)), '+/', '-_');

        return rtrim(config('app.url'), '/').'/v/'.$token;
    }

    public function openShortManagerLink(string $token): string
    {
        abort_unless(preg_match('/^[A-Za-z0-9_-]{32}$/D', $token), 404);
        $decoded = base64_decode(strtr($token, '-_', '+/'), true);
        abort_unless(is_string($decoded) && strlen($decoded) === 24, 404);
        $data = substr($decoded, 0, 8);
        ['order' => $id, 'expiry' => $expiry] = unpack('Norder/Nexpiry', $data);
        abort_if($expiry < now()->timestamp, 404);
        $order = Order::findOrFail($id);
        abort_unless(hash_equals($this->shortSignature($order, $data), substr($decoded, 8)), 404);

        return $this->managerLink($order, Carbon::createFromTimestamp($expiry));
    }

    private function shortSignature(Order $order, string $data): string
    {
        return substr(hash_hmac('sha256', 'return-sms|'.$data.'|'.$this->proof($order, 'manager'), config('app.key'), true), 0, 16);
    }

    public function phone(?string $value): ?string
    {
        return PhoneNumber::normalize(PhoneNumber::format($value));
    }

    public function proof(Order $order, string $method): string
    {
        $contact = match ($method) {
            'phone', 'manager' => $this->phone($order->customer_phone),
            default => $order->customer_email,
        };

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
