<?php

namespace App\Http\Controllers;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Services\B2bCompanyAccess;
use App\Services\Orders\CustomerOrderReturns;
use App\Services\Payments\WebpayService;
use App\Services\Shipping\Evropochta;
use App\Services\Shipping\EvropochtaShipmentException;
use Filament\Facades\Filament;
use Illuminate\Http\Request;

class AccountOrderController extends Controller
{
    public function show(Request $request, Order $order, WebpayService $webpay, B2bCompanyAccess $access, CustomerOrderReturns $returns)
    {
        $ownsOrder = (int) $order->user_id === (int) $request->user()->id;
        $client = $request->user()->activeB2bClient();
        $companyCanView = $client
            && $access->allows($request->user(), 'orders.view', $client)
            && $access->allUserIds($client)->contains((int) $order->user_id);
        abort_unless($ownsOrder || $companyCanView, 404);
        abort_unless($order->customerCanViewDetails(), 404);

        $order->loadMissing('items');
        $returnRequests = $ownsOrder && $order->delivery_type === 'evropochta'
            ? $order->customerReturns()->latest('id')->get()
            : new \Illuminate\Database\Eloquent\Collection;
        $returnQuantities = $ownsOrder && OrderReturn::allowsRequest($order) && $returnRequests->whereIn('status', OrderReturn::ACTIVE)->isEmpty()
            ? array_filter($returns->remaining($order, $returnRequests))
            : [];
        $showReturnForm = $returnQuantities !== [] && $request->boolean('return');

        return view('pages.account-order', [
            'order' => $order,
            'webpayCanPay' => $webpay->canPay($order),
            'webpayConfigured' => $webpay->configured(),
            'returnRequests' => $returnRequests,
            'returnQuantities' => $returnQuantities,
            'showReturnForm' => $showReturnForm,
            'returnBranches' => $showReturnForm ? $returns->branches() : [],
        ]);
    }

    public function requestReturn(Request $request, Order $order, CustomerOrderReturns $returns)
    {
        abort_unless((int) $order->user_id === (int) $request->user()->id && OrderReturn::allowsRequest($order), 404);
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:1500'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'quantities' => ['required', 'array'],
            'quantities.*' => ['nullable', 'integer', 'min:0'],
        ]);
        $returns->submit($order, $data);

        return redirect(route('account.orders.show', $order).'#order-return');
    }

    public function returnLabel(Request $request, Order $order, int $return, Evropochta $carrier)
    {
        $admin = $request->routeIs('admin.orders.returns.label');
        if ($admin) {
            abort_unless($request->user()?->canAccessPanel(Filament::getPanel('admin'))
                && OrderResource::getEloquentQuery()->whereKey($order->id)->exists()
                && OrderResource::canView($order), 404);
        } else {
            abort_unless((int) $order->user_id === (int) $request->user()->id, 404);
        }
        $record = $order->customerReturns()->findOrFail($return);
        abort_unless($record->status === 'ready' && filled($record->tracking_number), 404);

        try {
            $pdf = $carrier->shipmentLabel($record->tracking_number, 'address');
        } catch (EvropochtaShipmentException) {
            if ($admin) {
                return response()->view('filament.resources.orders.evropochta-label-pending', [
                    'message' => 'Этикетка возврата пока недоступна. Попробуйте снова чуть позже.',
                    'number' => $record->tracking_number,
                    'format' => Evropochta::LABEL_FORMATS['address'],
                    'retryUrl' => $request->url(),
                    'orderUrl' => OrderResource::getUrl('view', ['record' => $order], panel: 'admin'),
                ], 503, ['Cache-Control' => 'private, no-store']);
            }
            return redirect(route('account.orders.show', $order).'#order-return')
                ->with('order_return_label', 'Этикетка пока недоступна. Попробуйте снова чуть позже.');
        }

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=return-{$record->tracking_number}.pdf",
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
