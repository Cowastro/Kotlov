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

    private const OPTIONS = 'finshop:submission-options';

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
            Cache::forget(self::OPTIONS);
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
    public function find(string $number, bool $requireSubmitted = false): array
    {
        $order = $this->existingOrder($number);
        if ($order === null) {
            throw new DomainException('Finshop не подтвердил заявку с этим номером.');
        }
        if ($requireSubmitted && (int) ($order['status'] ?? 0) < 1) {
            throw new DomainException('Finshop ещё показывает черновик. Проверьте результат перед повтором.');
        }
        $status = $order['statusText'] ?? null;
        $amount = $order['totalPrice'] ?? null;
        $shipping = $order['shippingPrice'] ?? 0;
        $phone = is_string($order['clientPhone'] ?? null) ? PhoneNumber::normalize($order['clientPhone']) : null;
        if (! is_string($status) || blank($status) || mb_strlen($status) > 120
            || ! is_numeric($amount) || (float) $amount <= 0 || ! is_numeric($shipping) || (float) $shipping < 0) {
            throw new DomainException('Finshop вернул заявку без читаемого статуса или суммы.');
        }

        if ($phone === null) {
            throw new DomainException('Finshop не вернул телефон для сверки заказа.');
        }

        return ['number' => $number, 'status' => trim($status), 'amount' => round((float) $amount + (float) $shipping, 2), 'phone' => $phone];
    }

    public function existingOrder(string $number): ?array
    {
        $reply = $this->send('post', 'order/find', ['ApplicationNumber' => $number]);
        if ($reply->status() === 400 && (string) $reply->json('errorInfo.error') === '400') {
            return null;
        }

        $order = $reply->json('order');
        if (! $reply->successful() || ! is_array($order) || ($order['applicationNumber'] ?? null) !== $number) {
            throw new DomainException('Finshop не подтвердил заявку с этим номером.');
        }

        return $order;
    }

    public function submissionOptions(): array
    {
        return Cache::remember(self::OPTIONS, now()->addMinutes(15), function (): array {
            $categories = $this->json('post', 'util/categories')['categories'] ?? [];
            $settings = collect($this->json('get', 'util/settings/get')['questions'] ?? [])->keyBy('id');
            $allowedTypes = explode(';', (string) data_get($settings->get('SHOP_SETTING_PRODUCT_TYPE'), 'value'));
            if ($categories === [] || ! in_array('1', $allowedTypes, true)) {
                throw new DomainException('Finshop не вернул доступные категории или рассрочку для этого кабинета.');
            }

            return [
                'categories' => array_column($categories, 'name', 'id'),
                'days' => (int) data_get($settings->get('SHOP_SETTING_DELIVERY_DAYS'), 'value', 10),
                'expiry' => (int) data_get($settings->get('SHOP_SETTING_ACTION_TIME'), 'value', 7),
                'vat' => (string) data_get($settings->get('SHOP_SETTING_VAT'), 'value', '20'),
            ];
        });
    }

    public function reserveNumber(): string
    {
        $number = $this->json('post', 'util/uniqId')['id'] ?? null;
        if (! is_string($number) || ! preg_match(\App\Models\FinshopApplication::NUMBER_PATTERN, $number)) {
            throw new DomainException('Finshop не выдал номер новой заявки.');
        }

        return $number;
    }

    public function writeDraft(array $payload, ?array $draft): array
    {
        $profile = $this->json('post', 'setting/info');
        $payload += ['PhoneShop' => $profile['phoneNumber'] ?? '', 'ShopLogo' => $profile['logoUrl'] ?? '',
            'ShopName' => $profile['shopName'] ?? ''];

        if ($draft === null) {
            $this->json('post', 'draft/create', $payload);
        } else {
            $this->json('post', 'draft/update', $payload + ['DraftId' => $draft['externalShopOrderId']]);
        }

        return $payload;
    }

    public function submitDraft(array $payload, array $draft): void
    {
        $this->json('post', 'order/create', $payload + [
            'DraftId' => $draft['externalShopOrderId'],
            'ShopURL' => $draft['shopUrlLogo'] ?? '',
        ]);
    }

    private function json(string $method, string $path, array $data = []): array
    {
        $reply = $this->send($method, $path, $data);
        $result = $reply->json();
        if (! $reply->successful() || ! is_array($result) || (string) data_get($result, 'errorInfo.error') !== '0') {
            throw new DomainException('Finshop не подтвердил операцию. Проверьте данные заявки перед повтором.');
        }

        return $result;
    }

    private function send(string $method, string $path, array $data): \Illuminate\Http\Client\Response
    {
        $http = $this->request()->withHeader('session_token', $this->session());
        try {
            $reply = $method === 'get' ? $http->get($path) : $http->post($path, $data === [] ? new \stdClass : $data);
        } catch (ConnectionException) {
            throw new DomainException('Finshop временно не отвечает. Проверьте статус перед повторной отправкой.');
        }
        if (in_array($reply->status(), [401, 403], true)) {
            Cache::forget(self::SESSION);
            throw new DomainException('Сеанс Finshop истёк или доступ к заявке закрыт.');
        }

        return $reply;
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
