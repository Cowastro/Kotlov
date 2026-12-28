<?php

namespace App\Livewire;

use App\Models\Order;
use App\Services\Crm\OrderCustomerHistory;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

class OrderCustomerHistoryPanel extends Component
{
    #[Locked]
    public int $orderId;

    public function render(): View
    {
        return view('livewire.order-customer-history-panel', [
            'context' => app(OrderCustomerHistory::class)->inspect(Order::findOrFail($this->orderId), auth()->user()),
        ]);
    }
}
