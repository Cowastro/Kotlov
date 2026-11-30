<?php

namespace App\Console\Commands;

use App\Models\FinshopApplication;
use App\Models\Order;
use App\Services\Orders\FinshopOrderSync;
use App\Services\Orders\FinshopPortal;
use Illuminate\Console\Command;
use DomainException;

class SyncFinshopApplicationsCommand extends Command
{
    protected $signature = 'finshop:sync-applications';

    protected $description = 'Read statuses of linked installment applications from Finshop';

    public function handle(FinshopPortal $portal, FinshopOrderSync $sync): int
    {
        if (! $portal->enabled()) {
            return self::SUCCESS;
        }

        $applications = FinshopApplication::query()
            ->where('attempted_at', '<=', now()->subMinutes(15))
            ->whereNotIn('status', FinshopApplication::POSITIVE_STATUSES)
            ->whereHas('order', fn ($query) => $query->where('payment_type', 'installment_6')
                ->where('payment_status', 'pending')->whereNotIn('status', ['cancelled', 'completed', 'delivered']))
            ->with('order')->oldest('attempted_at')->limit(5)->get();

        foreach ($applications as $application) {
            try {
                $sync->refresh($application->order, $application->number, background: true);
            } catch (DomainException) {
                $this->warn('Finshop check failed for order '.$application->order_id);

                return self::FAILURE;
            }
        }

        $recoverable = Order::query()->operationallyActive()
            ->where('payment_type', 'installment_6')->where('payment_status', 'pending')
            ->whereNotNull('finshop_submission_number')->where('finshop_send_attempted_at', '<=', now()->subMinutes(2))
            ->whereDoesntHave('finshopApplication')
            ->where(fn ($query) => $query->whereNull('finshop_recovery_checked_at')
                ->orWhere('finshop_recovery_checked_at', '<=', now()->subMinutes(15)))
            ->oldest('finshop_recovery_checked_at')->limit(5)->get();

        foreach ($recoverable as $order) {
            Order::query()->whereKey($order->id)->update(['finshop_recovery_checked_at' => now()]);
            try {
                $sync->refresh($order, $order->finshop_submission_number, background: true, requireSubmitted: true);
            } catch (DomainException) {
                $this->warn('Finshop submission not yet verified for order '.$order->id);
            }
        }

        return self::SUCCESS;
    }
}
