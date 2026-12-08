<?php

namespace App\Http\Controllers;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Services\Orders\CustomerReturnReceipt;
use Filament\Facades\Filament;
use Illuminate\Http\Request;

class CustomerReturnReceiptController extends Controller
{
    public function __invoke(Request $request, Order $order, int $return, CustomerReturnReceipt $receipts)
    {
        abort_unless($request->user()?->canAccessPanel(Filament::getPanel('admin'))
            && OrderResource::getEloquentQuery()->whereKey($order->id)->exists()
            && OrderResource::canEdit($order), 404);
        $record = $order->customerReturns()->findOrFail($return);

        return response($receipts->contents($order, $record), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="return-receipt-'.$record->id.'.pdf"',
            'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
