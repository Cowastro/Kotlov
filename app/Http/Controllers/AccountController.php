<?php

namespace App\Http\Controllers;

use App\Enums\ClientType;
use App\Services\B2bAccessRequestNotifier;
use App\Services\B2bCatalogOfferResolver;
use App\Services\B2bClientWorkflow;
use App\Services\B2bCompanyAccess;
use App\Services\Orders\CustomerReturnAccess;
use App\Services\Payments\WebpayService;
use App\Services\Telephony\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class AccountController extends Controller
{
    public function index(Request $request, B2bCatalogOfferResolver $offerResolver, B2bCompanyAccess $access, WebpayService $webpay, CustomerReturnAccess $returnAccess)
    {
        $user = Auth::user();
        $linkedGuestOrders = $returnAccess->linkVerifiedGuestOrders($request, $user);

        $orders = $user->orders()
            ->with('items.product')
            ->orderByDesc('created_at')
            ->paginate(10);

        $webpayPayableOrderIds = $orders->getCollection()
            ->filter(fn ($order): bool => $webpay->canPay($order))
            ->modelKeys();

        $installerProfile = $user->installerProfile;
        $b2bClient = $user->activeB2bClient();
        $b2bCanCatalog = $user->isAdmin() || $access->allows($user, 'catalog.view', $b2bClient);
        $b2bCatalogGroups = $b2bCanCatalog ? $offerResolver->catalogGroups($user) : collect();
        $b2bPartnerNames = $b2bCanCatalog ? $offerResolver->partnerNames($user) : collect();

        return view('pages.account', compact(
            'user',
            'orders',
            'installerProfile',
            'b2bCatalogGroups',
            'b2bPartnerNames',
            'b2bClient',
            'b2bCanCatalog',
            'webpayPayableOrderIds',
            'linkedGuestOrders',
        ));
    }

    public function updateProfile(Request $request)
    {
        $user = Auth::user();

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
        ], [
            'name.required' => 'Введите имя.',
        ]);

        $profile = $request->only([
            'name',
            'phone',
        ]);
        if (array_key_exists('phone', $profile) && PhoneNumber::normalize($profile['phone']) !== PhoneNumber::normalize($user->phone)) {
            $profile['phone_verified_at'] = null;
        }
        $user->update($profile);

        return back()
            ->with('success', 'Профиль обновлён.')
            ->with('open_tab', 'profile');
    }

    public function updatePassword(Request $request)
    {
        $request->validate([
            'current_password' => ['required'],
            'password' => ['required', 'confirmed', 'min:8'],
        ], [
            'current_password.required' => 'Введите текущий пароль.',
            'password.required' => 'Введите новый пароль.',
            'password.confirmed' => 'Пароли не совпадают.',
            'password.min' => 'Пароль должен содержать минимум 8 символов.',
        ]);

        $user = Auth::user();

        if (! Hash::check($request->current_password, $user->password)) {
            return back()
                ->withErrors(['current_password' => 'Неверный текущий пароль.'])
                ->with('open_tab', 'security');
        }

        $user->update([
            'password' => Hash::make($request->password),
        ]);

        return back()
            ->with('success', 'Пароль успешно изменён.')
            ->with('open_tab', 'security');
    }

    public function b2bRequest(
        Request $request,
        B2bClientWorkflow $workflow,
        B2bAccessRequestNotifier $notifier,
    ) {
        $user = Auth::user();

        $request->validate([
            'client_type' => [
                'required',
                Rule::in([
                    ClientType::Wholesale->value,
                    ClientType::Installer->value,
                ]),
            ],
            'company_name' => ['required', 'string', 'max:255'],
            'company_inn' => ['nullable', 'string', 'max:50'],
            'b2b_comment' => ['nullable', 'string', 'max:1000'],
        ], [
            'client_type.required' => 'Выберите тип B2B-аккаунта.',
            'client_type.in' => 'Некорректный тип B2B-аккаунта.',
            'company_name.required' => 'Введите название компании.',
        ]);

        $user->update([
            'client_type' => ClientType::from($request->client_type),
            'b2b_approved' => false,
            'company_name' => $request->company_name,
            'company_inn' => $request->company_inn,
            'b2b_comment' => $request->b2b_comment,
        ]);

        $workflow->registerApplication($user->fresh(), $request->attributes->get('partner_attribution', []));
        $notifier->notify($user->fresh());

        return back()
            ->with('success', 'Заявка на B2B-доступ отправлена. После проверки администратор откроет специальные условия.')
            ->with('open_tab', 'b2b');
    }
}
