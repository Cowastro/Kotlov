<?php

namespace App\Services\Crm;

use App\Filament\Resources\ContactRequests\ContactRequestResource;
use App\Filament\Resources\DealByOrders\DealByOrderResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\ContactRequest;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders\OrderManagerAccess;
use App\Services\Telephony\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Read-only suggestions from explicitly saved phone fields; never links records. */
final class ContactRequestContext
{
    public function inspect(ContactRequest $lead, ?User $actor): array
    {
        $empty = ['phone' => null, 'display' => null, 'dialogs' => [], 'orders' => [], 'dialogs_more' => false, 'orders_more' => false];
        if (! $actor?->is_active || (int) auth()->id() !== (int) $actor->id || ! $actor->isManager()
            || ! ContactRequestResource::canView($lead) || ! $this->visibleLead($lead, $actor)) {
            return $empty;
        }
        $phone = PhoneNumber::normalize(PhoneNumber::format($lead->phone) ?? $lead->phone);
        $validPhone = $phone && preg_match('/^\d{10,15}$/D', $phone) && $this->samePhone($lead->phone, $phone);
        $email = filter_var(trim((string) $lead->email), FILTER_VALIDATE_EMAIL) ? mb_strtolower(trim($lead->email)) : null;
        if (! $validPhone) {
            $phone = null;
        }
        $result = $empty;
        $result['phone'] = $phone ? '+'.$phone : null;
        $result['display'] = $phone ? (PhoneNumber::format($lead->phone) ?? '+'.$phone) : null;
        if ($phone) {
            $dialogs = $this->matching(ContactRequestResource::getEloquentQuery(), 'phone', $phone)
                ->whereKeyNot($lead->id)
                ->where(fn (Builder $q) => $q->where('external_source', 'telegram_bot')->orWhere('source', 'telegram_channel'))
                ->latest('created_at')->latest('id')->cursor()
                ->filter(fn ($row) => $this->samePhone($row->phone, $phone)
                    && $this->visibleLead($row, $actor) && ContactRequestResource::canView($row))
                ->take(21)->values();
            $result['dialogs_more'] = $dialogs->count() > 20;
            $result['dialogs'] = $dialogs->take(20)->map(fn ($row) => [
                'id' => $row->id, 'label' => 'Telegram · обращение №'.$row->id,
                'date' => $row->created_at?->timezone('Europe/Minsk')->format('d.m.Y H:i'),
                'status' => ContactRequest::$statuses[$row->status] ?? $row->status,
                'url' => ContactRequestResource::getUrl('view', ['record' => $row], panel: 'admin'),
            ])->all();
        }
        if (OrderResource::canViewAny() || DealByOrderResource::canViewAny()) {
            $orders = Order::query()->whereDoesntHave('legacyB2bOrder')->with('dealByInbox')
                ->where(function (Builder $q) use ($lead, $phone, $email): void {
                    $q->whereKey($lead->order_id ?: 0);
                    if ($phone) {
                        $q->orWhere(fn (Builder $q) => $this->matching($q, 'customer_phone', $phone));
                    }
                    if ($email) {
                        $q->orWhereRaw('LOWER(TRIM(customer_email)) = ?', [$email]);
                    }
                })
                ->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [$lead->order_id ?: 0])
                ->latest('created_at')->latest('id')->lazy(100)
                ->filter(function (Order $row) use ($lead, $phone, $email, $actor): bool {
                    $resource = $row->dealByInbox ? DealByOrderResource::class : OrderResource::class;

                    return ((int) $row->id === (int) $lead->order_id || ($phone && $this->samePhone($row->customer_phone, $phone))
                            || ($email && mb_strtolower(trim((string) $row->customer_email)) === $email))
                        && $resource::canView($row) && app(OrderManagerAccess::class)->allows($actor, $row);
                })->take(21)->values();
            $result['orders_more'] = $orders->count() > 20;
            $result['orders'] = $orders->take(20)->map(function (Order $row) use ($lead, $phone): array {
                $resource = $row->dealByInbox ? DealByOrderResource::class : OrderResource::class;

                return [
                    'id' => $row->id, 'label' => $row->number,
                    'date' => $row->created_at?->timezone('Europe/Minsk')->format('d.m.Y H:i'),
                    'status' => Order::STATUSES[$row->status] ?? $row->status,
                    'basis' => (int) $row->id === (int) $lead->order_id ? 'Привязан к обращению'
                        : (($phone && $this->samePhone($row->customer_phone, $phone)) ? 'Совпадение по телефону' : 'Совпадение по email'),
                    'url' => $resource::getUrl('view', ['record' => $row], panel: 'admin'),
                ];
            })->all();
        }

        return $result;
    }

    public function linkedOrderUrl(ContactRequest $lead, ?User $actor): ?string
    {
        $order = $lead->order;
        if (! $actor?->is_active || (int) auth()->id() !== (int) $actor->id
            || ! $this->visibleLead($lead, $actor) || ! ContactRequestResource::canView($lead)
            || ! $order || ! app(OrderManagerAccess::class)->allows($actor, $order)) {
            return null;
        }
        $resource = $order->dealByInbox ? DealByOrderResource::class : OrderResource::class;

        return $resource::canView($order) ? $resource::getUrl('view', ['record' => $order], panel: 'admin') : null;
    }

    private function visibleLead(ContactRequest $lead, User $actor): bool
    {
        return $actor->isAdmin() || ! $lead->responsible_user_id || (int) $lead->responsible_user_id === (int) $actor->id;
    }

    private function samePhone(?string $value, string $phone): bool
    {
        return (bool) preg_match('/^[+\d\s().\-]+$/uD', trim((string) $value))
            && PhoneNumber::normalize(PhoneNumber::format($value) ?? $value) === $phone;
    }

    private function matching(Builder $query, string $column, string $phone): Builder
    {
        // Full-number variants from telephony lookup; bound values, no LIKE/suffix match.
        $expression = $query->getQuery()->getGrammar()->wrap($column);
        foreach (['+', ' ', '-', '(', ')', '.', "\u{00A0}", "\t", "\r", "\n"] as $separator) {
            $expression = "REPLACE({$expression}, '".str_replace("'", "''", $separator)."', '')";
        }

        $variants = PhoneNumber::databaseVariants($phone);
        if (str_starts_with($phone, '375') && strlen($phone) === 12) {
            $variants[] = '0'.substr($phone, 3);
        }

        return $query->whereIn(DB::raw($expression), $variants);
    }
}
