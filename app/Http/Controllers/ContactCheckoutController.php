<?php

namespace App\Http\Controllers;

use App\Models\ContactCheckoutLink;
use App\Services\Crm\ContactCheckoutOffers;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ContactCheckoutController extends Controller
{
    public function show(Request $request, string $token, ContactCheckoutOffers $offers)
    {
        $link = $offers->resolve($token);
        if ($link->order_id) {
            return response()->view('pages.contact-checkout-complete', ['minimalLayout' => true])->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer')->header('X-Robots-Tag', 'noindex, nofollow');
        }
        if ($error = $this->unavailable($link, $offers)) {
            return $error;
        }

        return $this->inContext($request, $link, $offers, function () use ($request, $link) {
            $view = app()->call([app(CheckoutController::class), 'index'], ['request' => $request]);
            if ($view instanceof View) {
                $view->with(['checkoutSubmitUrl' => route('contact-checkout.store', ['token' => $link->token_encrypted]), 'checkoutOffer' => $link, 'checkoutEvropochtaQuoteUrl' => route('contact-checkout.quote', ['token' => $link->token_encrypted])]);
            }

            return ($view instanceof Response ? $view : response($view))->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer')->header('X-Robots-Tag', 'noindex, nofollow');
        });
    }

    public function store(Request $request, string $token, ContactCheckoutOffers $offers)
    {
        $link = $offers->resolve($token);
        if ($link->order_id) {
            return redirect()->route('contact-checkout.show', ['token' => $token]);
        }
        if ($error = $this->unavailable($link, $offers)) {
            return $error;
        }

        return $this->inContext($request, $link, $offers, function () use ($request, $token) {
            $result = app()->call([app(CheckoutController::class), 'store'], ['request' => $request]);
            // Do not expose the normal order-success URL/PII through a bearer link.
            if ($request->attributes->get(ContactCheckoutOffers::ATTRIBUTE)->fresh()->order_id) {
                return redirect()->route('contact-checkout.show', ['token' => $token]);
            }

            return $result;
        });
    }

    public function quote(Request $request, string $token, ContactCheckoutOffers $offers)
    {
        $link = $offers->resolve($token);
        if ($error = $this->unavailable($link, $offers)) {
            return $error;
        }

        return $this->inContext($request, $link, $offers, fn () => app()->call([app(CheckoutController::class), 'quoteEvropochta'], ['request' => $request]));
    }

    private function unavailable(ContactCheckoutLink $link, ContactCheckoutOffers $offers)
    {
        try {
            $offers->assertUsable($link);
        } catch (HttpException $exception) {
            return response()->view('pages.contact-checkout-unavailable', [
                'message' => $exception->getMessage(), 'minimalLayout' => true,
            ], $exception->getStatusCode())->header('Cache-Control', 'no-store')
                ->header('Referrer-Policy', 'no-referrer')->header('X-Robots-Tag', 'noindex, nofollow');
        }

        return null;
    }

    private function inContext(Request $request, ContactCheckoutLink $link, ContactCheckoutOffers $offers, callable $action)
    {
        // This link is explicitly retail. Never route a B2B user's terms into a retail offer.
        abort_if($request->user()?->b2bClient()->exists(), 422, 'Откройте розничное оформление без входа в B2B-кабинет.');
        $session = $request->session();
        $keys = ['cart', 'cart_excluded_ids', 'cart_coupon'];
        $original = $session->only($keys);
        $session->forget($keys);
        $session->put('cart', $offers->cart($link));
        $request->attributes->set(ContactCheckoutOffers::ATTRIBUTE, $link);
        try {
            return $action();
        } finally {
            $session->forget($keys);
            $session->put($original);
            $request->attributes->remove(ContactCheckoutOffers::ATTRIBUTE);
        }
    }
}
