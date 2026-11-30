<?php

namespace App\Services\Orders;

use App\Services\Telephony\PhoneNumber;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use DomainException;

final class FinshopPortal
{
    private const SETTINGS = 'integrations/finshop/connection.enc';

    private const SESSION = 'finshop:portal-session';

    public function enabled(): bool
    {
        return (bool) ($this->settings()['enabled'] ?? false);
    }

    public function loginName(): ?string
    {
        return $this->settings()['login'] ?? null;
    }

    public function save(string $login, ?string $password, bool $enabled): void
    {
        Cache::lock('finshop:connection', 30)->block(3, function () use ($login, $password, $enabled): void {
            $old = $this->settings();
            $login = trim($login);
            $password = filled($password) ? $password : (($old['login'] ?? null) === $login ? ($old['password'] ?? '') : '');
            if ($login === '' || $password === '') {
                throw new DomainException('Укажите логин и пароль Finshop.');
            }

            if ($enabled) {
                $this->login($login, $password);
            }

            $content = Crypt::encryptString(json_encode(compact('login', 'password', 'enabled'), JSON_THROW_ON_ERROR));
            if (! Storage::disk('local')->put(self::SETTINGS, $content)) {
                throw new DomainException('Не удалось сохранить подключение Finshop.');
            }
            Cache::forget(self::SESSION);
        });
    }

    public function check(): void
    {
        $settings = $this->settings();
        if (blank($settings['login'] ?? null) || blank($settings['password'] ?? null)) {
            throw new DomainException('Сначала сохраните данные подключения Finshop.');
        }
        $this->login($settings['login'], $settings['password']);
    }

    /** @return array{number: string, status: string, amount: float, phone: string} */
    public function find(string $number): array
    {
        $token = $this->session();
        try {
            $reply = $this->request()->withHeader('session_token', $token)
                ->post('order/find', ['ApplicationNumber' => $number]);
        } catch (ConnectionException) {
            throw new DomainException('Finshop временно не отвечает.');
        }
        if (in_array($reply->status(), [401, 403], true)) {
            Cache::forget(self::SESSION);
            throw new DomainException('Сеанс Finshop истёк или доступ к заявке закрыт.');
        }
        $order = $reply->json('order');
        if (! $reply->successful() || ! is_array($order) || ($order['applicationNumber'] ?? null) !== $number) {
            throw new DomainException('Finshop не подтвердил заявку с этим номером.');
        }
        $status = $order['statusText'] ?? null;
        $amount = $order['totalPrice'] ?? null;
        $phone = is_string($order['clientPhone'] ?? null) ? PhoneNumber::normalize($order['clientPhone']) : null;
        if (! is_string($status) || blank($status) || mb_strlen($status) > 120 || ! is_numeric($amount) || (float) $amount <= 0) {
            throw new DomainException('Finshop вернул заявку без читаемого статуса или суммы.');
        }

        if ($phone === null) {
            throw new DomainException('Finshop не вернул телефон для сверки заказа.');
        }

        return ['number' => $number, 'status' => trim($status), 'amount' => round((float) $amount, 2), 'phone' => $phone];
    }

    private function settings(): array
    {
        $disk = Storage::disk('local');

        return $disk->exists(self::SETTINGS)
            ? json_decode(Crypt::decryptString($disk->get(self::SETTINGS)), true, flags: JSON_THROW_ON_ERROR)
            : [];
    }

    private function session(): string
    {
        return Cache::lock('finshop:connection', 30)->block(3, function (): string {
            $settings = $this->settings();
            if (! ($settings['enabled'] ?? false)) {
                throw new DomainException('Синхронизация Finshop отключена. Обратитесь к администратору.');
            }
            $encrypted = Cache::remember(self::SESSION, now()->addMinutes(10),
                fn (): string => Crypt::encryptString($this->login($settings['login'], $settings['password'])));

            return Crypt::decryptString($encrypted);
        });
    }

    private function login(string $login, string $password): string
    {
        try {
            $reply = $this->request()->post('auth/login', compact('login', 'password'));
        } catch (ConnectionException) {
            throw new DomainException('Finshop временно не отвечает.');
        }
        $token = $reply->json('sessionToken');
        if (! $reply->successful() || ! is_string($token) || blank($token) || preg_match('/[\r\n]/', $token)) {
            throw new DomainException('Finshop не подтвердил вход. Проверьте реквизиты партнёрского кабинета.');
        }

        return $token;
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl('https://shop.finshop.by/services/external/shop/v1')
            ->acceptJson()
            ->asJson()
            ->withoutRedirecting()
            ->connectTimeout(4)
            ->timeout(10);
    }
}
