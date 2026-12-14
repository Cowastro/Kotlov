<?php

namespace App\Http\Controllers;

use App\Models\CommercialDocumentAccountSave;
use App\Services\CommercialDocuments\CommercialDocumentPortal;
use App\Services\CommercialDocuments\CommercialOfferAccount;
use Illuminate\Http\Request;

final class AccountCommercialOffersController extends Controller
{
    public function index(Request $request, CommercialOfferAccount $account)
    {
        $saved = CommercialDocumentAccountSave::where('user_id', $request->user()->id)->with('document', 'link')->latest('id')->get()
            ->filter(fn ($row) => $row->document && $account->isRecipient($request->user(), $row->document));

        return response()->view('pages.account-commercial-offers', ['savedOffers' => $saved])
            ->header('Cache-Control', 'private, no-store, max-age=0')->header('Referrer-Policy', 'no-referrer')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function open(int $save, Request $request, CommercialOfferAccount $account, CommercialDocumentPortal $portal)
    {
        $saved = CommercialDocumentAccountSave::where('user_id', $request->user()->id)->with('document', 'link')->findOrFail($save);
        abort_unless($account->isRecipient($request->user(), $saved->document), 404);
        if (! $saved->link?->isUsable()) {
            return response()->view('commercial-portal.unavailable', ['message' => 'Срок ссылки истёк или доступ отозван. Обратитесь к менеджеру за обновлённым предложением.'], 410)
                ->header('Cache-Control', 'private, no-store, max-age=0')->header('Referrer-Policy', 'no-referrer');
        }
        // Account ownership never replaces the existing device/OTP protection.
        $url = $portal->authorizedSession($saved->link, $request)
            ? route('commercial-portal.show', $saved->link->public_id) : $portal->url($saved->link);

        return redirect()->to($url)->header('Cache-Control', 'private, no-store, max-age=0')->header('Referrer-Policy', 'no-referrer');
    }
}
