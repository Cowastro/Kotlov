<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\InstallerPhoneAccess;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class InstallerEmailLinkController extends Controller
{
    private const PENDING = 'installer_pending_email';

    public function send(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless(InstallerPhoneAccess::hasPhoneSession($request) && InstallerPhoneAccess::canLinkEmail($user), 403);

        $request->merge(['email' => strtolower(trim($request->string('email')->toString()))]);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:150', 'not_regex:/@profiles\.kotlov\.by$/iD', Rule::unique(User::class)],
        ]);

        $token = bin2hex(random_bytes(32));
        $url = URL::temporarySignedRoute('b2b.installer-email.confirm', now()->addMinutes(30), ['token' => $token]);

        try {
            Mail::mailer('transactional')->raw(
                "Чтобы привязать e-mail к кабинету монтажника, откройте ссылку в том же браузере, где вы вошли по SMS. Ссылка действует 30 минут.\n\n".$url,
                fn (Message $message) => $message->from(config('mail.transactional_from.address'), config('mail.transactional_from.name'))->to($data['email'])->subject('KOTLOV — подтверждение e-mail'),
            );
        } catch (Throwable $exception) {
            report($exception);

            return back()->withErrors(['email' => 'Не удалось отправить письмо. Попробуйте позже.']);
        }

        $request->session()->put(self::PENDING, ['token' => $token, 'email' => $data['email'], 'user_id' => $user->id]);

        return to_route('b2b.cabinet', ['section' => 'page'])
            ->with('success', 'Отправили письмо. Откройте ссылку в этом же браузере, чтобы привязать e-mail.');
    }

    public function confirm(Request $request): RedirectResponse
    {
        $user = $request->user();
        $pending = $request->session()->get(self::PENDING);
        abort_unless(InstallerPhoneAccess::hasPhoneSession($request) && $pending && $pending['user_id'] === $user->id
            && hash_equals($pending['token'], $request->string('token')->toString()), 403);

        try {
            DB::transaction(function () use ($user, $pending): void {
                $account = User::query()->lockForUpdate()->findOrFail($user->id);
                abort_unless(InstallerPhoneAccess::canLinkEmail($account), 403);
                $account->forceFill(['email' => $pending['email'], 'email_verified_at' => now()])->save();
                $client = $account->b2bClient()->firstOrFail();
                if (blank($client->contact_email) || str_ends_with(strtolower($client->contact_email), '@profiles.kotlov.by')) {
                    $client->update(['contact_email' => $pending['email']]);
                }
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'Этот e-mail уже используется. Укажите другой адрес.']);
        }

        $request->session()->forget(self::PENDING);

        return to_route('b2b.cabinet', ['section' => 'page'])
            ->with('success', 'E-mail подтверждён и привязан. Чтобы войти по e-mail, задайте пароль через «Забыли пароль?» на странице входа.');
    }
}
