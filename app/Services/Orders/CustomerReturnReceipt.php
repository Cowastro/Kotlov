<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\User;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class CustomerReturnReceipt
{
    public function record(Order $order, int $returnId, array $data, int $actor, bool $receive = true): void
    {
        $data['receipt_notes'] = trim((string) ($data['receipt_notes'] ?? ''));
        $data = Validator::make($data, [
            'receipt_confirmed' => ['required', 'accepted'],
            'receipt_notes' => ['required', 'string', 'max:1500'],
            'receipt_refund_amount' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
        ])->validate();
        $path = null;
        try {
            DB::transaction(function () use ($order, $returnId, $data, $actor, $receive, &$path): void {
                $order = Order::query()->lockForUpdate()->findOrFail($order->id);
                $return = $order->customerReturns()->lockForUpdate()->findOrFail($returnId);
                if ($return->status !== ($receive ? 'ready' : 'received') || $return->receipt_path) {
                    throw ValidationException::withMessages(['return_request' => 'Приём уже оформлен или статус изменился. Обновите страницу.']);
                }
                $amount = round((float) $data['receipt_refund_amount'], 2);
                $paid = (float) $order->customerReturns()->where('status', 'refunded')->sum('refund_amount');
                if ($amount > round((float) $order->total - $paid, 2)) {
                    throw ValidationException::withMessages(['receipt_refund_amount' => 'Сумма превышает остаток оплаты по заказу.']);
                }
                $staff = User::query()->findOrFail($actor);
                app(OrderManagerAccess::class)->assertCanManage($order, $staff);
                $seller = app(CustomerReturnSeller::class)->resolve($order);
                $at = now();
                $pdf = $this->pdf([
                    'seller' => $seller, 'order' => $order, 'return' => $return,
                    'notes' => $data['receipt_notes'], 'amount' => $amount,
                    'receivedAt' => $receive ? $at : $return->received_at,
                    'receivedBy' => $receive ? $staff->name : User::find($return->received_by)?->name,
                    'createdAt' => $at, 'createdBy' => $staff->name,
                ]);
                $path = 'order-return-documents/'.$order->id.'/'.$return->id.'/'.Str::uuid().'.pdf';
                if (! Storage::disk('local')->put($path, $pdf)) {
                    throw ValidationException::withMessages(['return_request' => 'Акт не сохранён. Приём не подтверждён; повторите попытку.']);
                }
                $changes = [
                    'receipt_path' => $path, 'receipt_sha256' => hash('sha256', $pdf),
                    'receipt_refund_amount' => $amount, 'receipt_seller' => $seller, 'receipt_created_at' => $at, 'receipt_created_by' => $actor,
                ];
                if ($receive) {
                    $changes += ['status' => 'received', 'received_at' => $at, 'received_by' => $actor];
                }
                $return->update($changes);
            });
        } catch (Throwable $error) {
            if ($path !== null) {
                Storage::disk('local')->delete($path);
            }
            throw $error;
        }
    }

    public function contents(Order $order, OrderReturn $return): string
    {
        $prefix = 'order-return-documents/'.$order->id.'/'.$return->id.'/';
        if (! $return->receipt_path || ! str_starts_with($return->receipt_path, $prefix)
            || ! preg_match('/^[a-f0-9-]+\.pdf$/D', substr($return->receipt_path, strlen($prefix)))
            || ! Storage::disk('local')->exists($return->receipt_path)) {
            throw ValidationException::withMessages(['return_request' => 'Сначала сохраните акт приёма возвращённого товара.']);
        }
        $pdf = Storage::disk('local')->get($return->receipt_path);
        if (! is_string($pdf) || ! hash_equals((string) $return->receipt_sha256, hash('sha256', $pdf))) {
            throw ValidationException::withMessages(['return_request' => 'Не удалось проверить сохранённый акт. Выплата не отмечена; обратитесь к администратору.']);
        }

        return $pdf;
    }

    public function pdf(array $snapshot): string
    {
        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);
        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('pdf.customer-return-receipt', $snapshot)->render(), 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();

        return $pdf->output();
    }
}
