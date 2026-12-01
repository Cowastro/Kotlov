<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderReturn;
use App\Services\Orders\CustomerOrderReturns;
use App\Services\PhoneVerificationService;
use App\Services\Shipping\Evropochta;
use App\Services\Shipping\EvropochtaShipmentException;
use App\Services\Telephony\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class CustomerReturnController extends Controller
{
    public function sendAccess(Request $request, PhoneVerificationService $verification)
    {
        $data = $request->validate([
            'order_number' => ['required', 'string', 'max:50'],
            'tracking_number' => ['required', 'string', 'regex:/^BY\d{12}$/iD'],
            'access_method' => ['required', 'in:email,phone'],
            'phone' => ['required_if:access_method,phone', 'nullable', 'string', 'max:30'],
        ], ['tracking_number.regex' => 'Проверьте трек-номер Европочты. Он начинается с BY и содержит 12 цифр.']);

        $order = Order::query()->where('number', strtoupper(trim($data['order_number'])))
            ->where('evropochta_tracking_number', strtoupper($data['tracking_number']))->first();

        if ($data['access_method'] === 'phone') {
            $phone = $verification->normalize($data['phone']);
            $request->session()->forget('customer_return_sms');
            $challenge = null;
            if ($order && OrderReturn::allowsRequest($order) && $this->orderPhone($order) === $phone && config('services.sms_by.enabled')) {
                try {
                    $challenge = $verification->request($phone, $request->ip());
                } catch (ValidationException) {
                    // Same response for an unknown order, a mismatch and a rate-limited number.
                } catch (Throwable $error) {
                    logger()->warning('Could not send return verification code.', ['exception_type' => $error::class]);
                }
            }
            $request->session()->put('customer_return_sms', [
                'token' => $challenge?->token, 'order_id' => $challenge ? $order->id : null,
            ]);

            return redirect(route('customer-returns.index').'#return-form')->with('return_sms_sent', true);
        }

        if ($order && OrderReturn::allowsRequest($order) && filter_var($order->customer_email, FILTER_VALIDATE_EMAIL)) {
            RateLimiter::attempt('return-link:'.$order->id, 1, function () use ($order): void {
                $path = $this->signedAccess($order, 'email');
                $link = rtrim(config('app.url'), '/').$path;
                try {
                    Mail::raw("Чтобы подать заявку или посмотреть её статус, откройте ссылку:\n".$link
                        ."\n\nСсылка действует 30 минут. Если вы не запрашивали возврат, проигнорируйте письмо.",
                        fn (Message $message) => $message->to($order->customer_email)->subject('KOTLOV — заявка на возврат'));
                } catch (Throwable $error) {
                    logger()->warning('Could not send return access link.', ['exception_type' => $error::class]);
                }
            }, 120);
        }

        return redirect(route('customer-returns.index').'#return-form')->with('return_access_sent', true);
    }

    public function confirmPhone(Request $request, PhoneVerificationService $verification)
    {
        $data = $request->validate(['phone_code' => ['required', 'digits:6']]);
        $pending = $request->session()->get('customer_return_sms', []);
        $order = isset($pending['order_id']) ? Order::query()->find($pending['order_id']) : null;
        $phone = $order ? $this->orderPhone($order) : null;
        if (! $phone || empty($pending['token']) || ! OrderReturn::allowsRequest($order)) {
            throw ValidationException::withMessages(['phone_code' => 'Код недействителен. Проверьте номер заказа, трек и телефон или запросите новый код.']);
        }

        $verified = Cache::lock('return-sms:'.$pending['token'], 10)->get(fn () => $verification
            ->verifyAndConsume($pending['token'], $phone, $data['phone_code']));
        if (! $verified) {
            throw ValidationException::withMessages(['phone_code' => 'Код уже проверяется. Повторите попытку.']);
        }

        $request->session()->forget('customer_return_sms');
        $request->session()->regenerate();
        $request->session()->put('customer_return_phone.'.$order->id, $this->proof($order, 'phone'));
        $user = $request->user();
        if ($user && ! $user->isManager()) {
            // Confirm the profile phone or bind it when there is no phone yet. Changing an existing number stays in the profile.
            if (blank($user->phone) || PhoneNumber::normalize(PhoneNumber::format($user->phone)) === $phone) {
                $user->update(['phone' => $phone, 'phone_verified_at' => now()]);
            }
        }

        return redirect($this->signedAccess($order, 'phone').'#order-return');
    }

    public function guest(Request $request, Order $order, CustomerOrderReturns $returns): Response
    {
        $method = $this->verifyOrder($request, $order);
        if ($request->isMethod('POST')) {
            $returns->submit($order, $returns->validateRequest($request));

            return redirect($request->getRequestUri().'#order-return');
        }

        $returnRequests = $order->customerReturns()->latest('id')->get();
        $returnQuantities = $returnRequests->whereIn('status', OrderReturn::ACTIVE)->isEmpty()
            ? array_filter($returns->remaining($order, $returnRequests))
            : [];
        $labelLinks = $returnRequests->where('status', 'ready')->mapWithKeys(fn (OrderReturn $record) => [
            $record->id => URL::temporarySignedRoute('customer-returns.guest-label', now()->addMinutes(15),
                ['order' => $order->id, 'return' => $record->id, 'method' => $method, 'proof' => $this->proof($order, $method)], absolute: false),
        ])->all();

        return response()->view('pages.customer-return-guest', [
            'order' => $order, 'returnRequests' => $returnRequests, 'returnQuantities' => $returnQuantities,
            'showReturnForm' => $returnQuantities !== [], 'returnBranches' => $returnQuantities ? $returns->branches() : [],
            'returnSubmitUrl' => $request->getRequestUri(), 'returnLabelUrls' => $labelLinks,
        ])->withHeaders($this->privateHeaders());
    }

    public function label(Request $request, Order $order, int $return, Evropochta $carrier): Response
    {
        $this->verifyOrder($request, $order);
        $record = $order->customerReturns()->findOrFail($return);
        abort_unless($record->status === 'ready' && filled($record->tracking_number), 404);
        try {
            $pdf = $carrier->shipmentLabel($record->tracking_number, 'address');
        } catch (EvropochtaShipmentException) {
            return response('Этикетка пока недоступна. Попробуйте снова чуть позже.', 503, $this->privateHeaders());
        }

        return response($pdf, 200, $this->privateHeaders() + [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => "inline; filename=return-{$record->tracking_number}.pdf",
        ]);
    }

    private function verifyOrder(Request $request, Order $order): string
    {
        $method = $request->query('method');
        abort_unless(OrderReturn::allowsRequest($order) && in_array($method, ['email', 'phone'], true), 404);
        $proof = $this->proof($order, $method);
        abort_unless(hash_equals($proof, (string) $request->query('proof')) && match ($method) {
            'email' => filled($order->customer_email),
            'phone' => hash_equals($proof, (string) $request->session()->get('customer_return_phone.'.$order->id)),
        }, 404);

        return $method;
    }

    private function proof(Order $order, string $method): string
    {
        $contact = $method === 'phone' ? $this->orderPhone($order) : $order->customer_email;

        return hash_hmac('sha256', implode('|', [$method, $order->id, $contact, $order->evropochta_tracking_number]), config('app.key'));
    }

    private function signedAccess(Order $order, string $method): string
    {
        return URL::temporarySignedRoute('customer-returns.guest', now()->addMinutes(30),
            ['order' => $order->id, 'method' => $method, 'proof' => $this->proof($order, $method)], absolute: false);
    }

    private function orderPhone(Order $order): ?string
    {
        return PhoneNumber::normalize(PhoneNumber::format($order->customer_phone));
    }

    private function privateHeaders(): array
    {
        return ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow'];
    }
}
