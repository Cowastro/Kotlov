<?php

namespace App\Services\Crm;

use App\Filament\Resources\ContactRequests\ContactRequestResource;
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
        $phone = PhoneNumber::normalize($lead->phone);
        if (! $phone || ! preg_match('/^\d{10,15}$/D', $phone) || ! $this->samePhone($lead->phone, $phone)) {
            return $empty;
        }
        $result = $empty;
        $result['phone'] = '+'.$phone;
        $result['display'] = PhoneNumber::format($lead->phone) ?? '+'.$phone;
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
        if (OrderResource::canViewAny()) {
            $orders = $this->matching(OrderResource::getEloquentQuery(), 'customer_phone', $phone)
                ->latest('created_at')->latest('id')->cursor()
                ->filter(fn ($row) => $this->samePhone($row->customer_phone, $phone)
                    && OrderResource::canView($row) && app(OrderManagerAccess::class)->allows($actor, $row))
                ->take(21)->values();
            $result['orders_more'] = $orders->count() > 20;
            $result['orders'] = $orders->take(20)->map(fn ($row) => [
                'id' => $row->id, 'label' => $row->number,
                'date' => $row->created_at?->timezone('Europe/Minsk')->format('d.m.Y H:i'),
                'status' => Order::STATUSES[$row->status] ?? $row->status,
                'url' => OrderResource::getUrl('view', ['record' => $row], panel: 'admin'),
            ])->all();
        }

        return $result;
    }

    private function visibleLead(ContactRequest $lead, User $actor): bool
    {
        return $actor->isAdmin() || ! $lead->responsible_user_id || (int) $lead->responsible_user_id === (int) $actor->id;
    }

    private function samePhone(?string $value, string $phone): bool
    {
        return (bool) preg_match('/^[+\d\s().\-]+$/uD', trim((string) $value))
            && PhoneNumber::normalize($value) === $phone;
    }

    private function matching(Builder $query, string $column, string $phone): Builder
    {
        // Full-number variants from telephony lookup; bound values, no LIKE/suffix match.
        $expression = $query->getQuery()->getGrammar()->wrap($column);
        foreach (['+', ' ', '-', '(', ')', '.', "\u{00A0}", "\t", "\r", "\n"] as $separator) {
            $expression = "REPLACE({$expression}, '".str_replace("'", "''", $separator)."', '')";
        }

        return $query->whereIn(DB::raw($expression), PhoneNumber::databaseVariants($phone));
    }
}
