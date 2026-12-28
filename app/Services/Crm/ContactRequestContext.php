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
        $phone = $this->phone($lead->phone);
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
        $result = array_replace($result, $this->ordersForPage([$lead], $actor)[$lead->id] ?? []);

        return $result;
    }

    /** One lookup for a visible page, also used by the single-card context. */
    public function ordersForPage(iterable $records, ?User $actor): array
    {
        $leads = collect($records)->keyBy('id');
        $result = $leads->map(fn () => ['orders' => [], 'orders_more' => false])->all();
        if (! $actor?->is_active || (int) auth()->id() !== (int) $actor->id || ! $actor->isManager()
            || (! OrderResource::canViewAny() && ! DealByOrderResource::canViewAny())) {
            return $result;
        }
        $leads = $leads->filter(fn ($lead) => ContactRequestResource::canView($lead) && $this->visibleLead($lead, $actor));
        $phones = $leads->map(fn ($lead) => $this->phone($lead->phone));
        $emails = $leads->map(fn ($lead) => filter_var(trim((string) $lead->email), FILTER_VALIDATE_EMAIL)
            ? mb_strtolower(trim($lead->email)) : null);
        $ids = $leads->pluck('order_id')->filter()->unique()->values()->all();
        if (! $ids && $phones->filter()->isEmpty() && $emails->filter()->isEmpty()) {
            return $result;
        }
        $orders = Order::query()->whereDoesntHave('legacyB2bOrder')
            ->with('dealByInbox:id,order_id')
            ->where(function (Builder $q) use ($ids, $phones, $emails): void {
                $q->whereIn('id', $ids);
                if ($phones->filter()->isNotEmpty()) {
                    $q->orWhere(fn (Builder $q) => $this->matching($q, 'customer_phone', $phones->filter()->unique()->values()->all()));
                }
                if ($emails->filter()->isNotEmpty()) {
                    $q->orWhereIn(DB::raw('LOWER(TRIM(customer_email))'), $emails->filter()->unique()->values()->all());
                }
            })->latest('created_at')->latest('id')
            ->get(['id', 'number', 'status', 'created_at', 'customer_phone', 'customer_email', 'manager_id', 'assigned_to', 'availability_confirmed_by']);
        // Resolve legacy text owners once per page, using the same matching rules as Order::managerIdFor.
        $legacyOwner = null;
        if (! $actor->isAdmin() && $orders->contains(fn ($row) => ! $row->manager_id && filled($row->assigned_to))) {
            $users = User::query()->get(['id', 'name', 'telegram_username']);
            $legacyOwner = function (?string $value) use ($users): ?int {
                $name = mb_strtolower(ltrim(trim((string) $value), '@'));
                if ($name === '') {
                    return null;
                }

                return $users->first(fn ($user) => mb_strtolower(ltrim((string) $user->telegram_username, '@')) === $name
                    || mb_strtolower(trim((string) $user->name)) === $name)?->id;
            };
        }
        $orders = $orders->filter(function (Order $row) use ($actor, $legacyOwner): bool {
            $resource = $row->dealByInbox ? DealByOrderResource::class : OrderResource::class;

            return $resource::canView($row) && app(OrderManagerAccess::class)->allows($actor, $row, $legacyOwner);
        });
        foreach ($leads as $lead) {
            $phone = $phones[$lead->id];
            $email = $emails[$lead->id];
            $matches = $orders->filter(fn (Order $row) => (int) $row->id === (int) $lead->order_id
                || ($phone && $this->samePhone($row->customer_phone, $phone))
                || ($email && mb_strtolower(trim((string) $row->customer_email)) === $email))
                ->sortBy(fn ($row) => (int) $row->id === (int) $lead->order_id ? 0 : 1, SORT_REGULAR)->values();
            $result[$lead->id] = ['orders_more' => $matches->count() > 20,
                'orders' => $matches->take(20)->map(function (Order $row) use ($lead, $phone): array {
                    $resource = $row->dealByInbox ? DealByOrderResource::class : OrderResource::class;

                    return ['id' => $row->id, 'label' => $row->number,
                        'date' => $row->created_at?->timezone('Europe/Minsk')->format('d.m.Y H:i'),
                        'status' => Order::STATUSES[$row->status] ?? $row->status,
                        'basis' => (int) $row->id === (int) $lead->order_id ? 'Привязан к обращению'
                            : (($phone && $this->samePhone($row->customer_phone, $phone)) ? 'Совпадение по телефону' : 'Совпадение по email'),
                        'url' => $resource::getUrl('view', ['record' => $row], panel: 'admin')];
                })->all()];
        }

        return $result;
    }

    private function phone(?string $value): ?string
    {
        $phone = PhoneNumber::normalize(PhoneNumber::format($value) ?? $value);

        return $phone && preg_match('/^\d{10,15}$/D', $phone) && $this->samePhone($value, $phone) ? $phone : null;
    }

    public function canReadOrder(Order $order, ?User $actor): bool
    {
        if (! $actor?->is_active || (int) auth()->id() !== (int) $actor->id || ! $actor->isManager()) {
            return false;
        }
        $resource = $order->dealByInbox ? DealByOrderResource::class : OrderResource::class;

        return $resource::canView($order) && app(OrderManagerAccess::class)->allows($actor, $order);
    }

    /** Reverse lookup: explicit order_id and saved contact candidates, without writing links. */
    public function requestsForOrder(Order $order, ?User $actor): array
    {
        $empty = ['entries' => [], 'more' => false];
        if (! $this->canReadOrder($order, $actor) || ! ContactRequestResource::canViewAny()) {
            return $empty;
        }
        $phone = $this->phone($order->customer_phone);
        $email = filter_var(trim((string) $order->customer_email), FILTER_VALIDATE_EMAIL)
            ? mb_strtolower(trim($order->customer_email)) : null;
        $leads = ContactRequestResource::getEloquentQuery()
            ->where(function (Builder $q) use ($order, $phone, $email): void {
                $q->where('order_id', $order->id);
                if ($phone) {
                    $q->orWhere(fn (Builder $q) => $this->matching($q, 'phone', $phone));
                }
                if ($email) {
                    $q->orWhereRaw('LOWER(TRIM(email)) = ?', [$email]);
                }
            })
            ->orderByRaw('CASE WHEN order_id = ? THEN 0 ELSE 1 END', [$order->id])
            ->latest('updated_at')->latest('id')->cursor()
            ->filter(fn ($lead) => ContactRequestResource::canView($lead) && $this->visibleLead($lead, $actor))
            ->take(21)->values();

        return ['more' => $leads->count() > 20, 'entries' => $leads->take(20)->map(fn ($lead) => [
            'id' => $lead->id, 'label' => 'Обращение №'.$lead->id.' · '.$lead->channelLabel(),
            'date' => $lead->updated_at?->timezone('Europe/Minsk')->format('d.m.Y H:i'),
            'status' => ContactRequest::$statuses[$lead->status] ?? $lead->status,
            'explicit' => (int) $lead->order_id === (int) $order->id,
            'other_order' => filled($lead->order_id) && (int) $lead->order_id !== (int) $order->id,
            'basis' => (int) $lead->order_id === (int) $order->id ? 'Привязано к заказу'
                : (($phone && $this->samePhone($lead->phone, $phone)) ? 'Совпадение по телефону' : 'Совпадение по email'),
            'url' => ContactRequestResource::getUrl('view', ['record' => $lead], panel: 'admin'),
        ])->all()];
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

    private function matching(Builder $query, string $column, string|array $phone): Builder
    {
        // Full-number variants from telephony lookup; bound values, no LIKE/suffix match.
        $expression = $query->getQuery()->getGrammar()->wrap($column);
        foreach (['+', ' ', '-', '(', ')', '.', "\u{00A0}", "\t", "\r", "\n"] as $separator) {
            $expression = "REPLACE({$expression}, '".str_replace("'", "''", $separator)."', '')";
        }

        $variants = [];
        foreach ((array) $phone as $number) {
            $variants = [...$variants, ...PhoneNumber::databaseVariants($number)];
            if (str_starts_with($number, '375') && strlen($number) === 12) {
                $variants[] = '0'.substr($number, 3);
            }
        }

        return $query->whereIn(DB::raw($expression), $variants);
    }
}
