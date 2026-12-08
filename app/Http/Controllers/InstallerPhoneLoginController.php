<?php

namespace App\Http\Controllers;

use App\Services\InstallerPhoneAccess;
use App\Services\PhoneVerificationService;
use App\Services\Telephony\PhoneNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class InstallerPhoneLoginController extends Controller
{
    private const PENDING = 'installer_phone_challenge';

    public function show(Request $request): View|RedirectResponse
    {
        if ($request->user()) {
            return to_route('b2b.cabinet', ['section' => 'page']);
        }

        return view('pages.b2b.installer-phone-login', [
            'pending' => $request->session()->get(self::PENDING),
        ]);
    }

    public function send(Request $request, PhoneVerificationService $verification): RedirectResponse
    {
        abort_if($request->user(), 403);
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:30', 'regex:/^\+?[0-9()\s.\/-]+$/uD'],
        ]);

        $phone = $verification->normalize(PhoneNumber::normalize($data['phone']) ?? '');
        $user = InstallerPhoneAccess::account($phone);
        $challenge = null;

        $previous = $request->session()->get(self::PENDING);
        if ($user && config('services.sms_by.enabled')) {
            try {
                $challenge = $verification->request($phone, $request->ip());
            } catch (ValidationException) {
                if ($previous && $previous['phone'] === $phone && $previous['user_id'] === $user->id) {
                    return to_route('b2b.installer-phone');
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $request->session()->put(self::PENDING, [
            'phone' => $phone,
            'user_id' => $challenge ? $user->id : null,
            'token' => $challenge?->token,
        ]);

        return to_route('b2b.installer-phone');
    }

    public function confirm(Request $request, PhoneVerificationService $verification): RedirectResponse
    {
        abort_if($request->user(), 403);
        $data = $request->validate(['phone_code' => ['required', 'digits:6']]);
        $pending = $request->session()->get(self::PENDING);
        $user = $pending && $pending['token'] ? InstallerPhoneAccess::account($pending['phone']) : null;

        if (! $user || $user->id !== $pending['user_id']) {
            throw ValidationException::withMessages([
                'phone_code' => 'Код недействителен. Проверьте номер из заявки и запросите код снова.',
            ]);
        }

        $verified = Cache::lock('installer-login-sms:'.$pending['token'], 10)->get(fn () => $verification
            ->verifyAndConsume($pending['token'], $pending['phone'], $data['phone_code']));

        if (! $verified) {
            throw ValidationException::withMessages(['phone_code' => 'Код уже проверяется. Повторите попытку.']);
        }

        $user->forceFill(['phone_verified_at' => now()])->save();
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->forget(self::PENDING);
        $request->session()->put(InstallerPhoneAccess::LOGIN_SESSION, [$user->id, $pending['phone']]);

        return to_route('b2b.cabinet', ['section' => 'page']);
    }
}
