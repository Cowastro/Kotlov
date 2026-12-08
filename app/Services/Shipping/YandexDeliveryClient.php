<?php

namespace App\Services\Shipping;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class YandexDeliveryClient
{
    private const BASE = 'https://b2b.taxi.yandex.net/b2b/cargo/integration/v2/';

    public function quote(array $body): array
    {
        return $this->request('check-price', $body);
    }

    public function create(array $body, string $requestId): array
    {
        return $this->request('claims/create', $body, ['request_id' => $requestId]);
    }

    public function edit(string $id, int $version, array $body): array
    {
        unset($body['auto_accept']);

        return $this->request('claims/edit', $body, ['claim_id' => $id, 'version' => $version]);
    }

    public function info(string $id): array
    {
        return $this->request('claims/info', [], ['claim_id' => $id]);
    }

    public function accept(string $id, int $version): array
    {
        return $this->request('claims/accept', ['version' => $version], ['claim_id' => $id]);
    }

    public function cancelInfo(string $id): array
    {
        return $this->request('claims/cancel-info', [], ['claim_id' => $id]);
    }

    public function cancel(string $id, int $version, string $state): array
    {
        return $this->request('claims/cancel', ['version' => $version, 'cancel_state' => $state], ['claim_id' => $id]);
    }

    public function tracking(string $id): array
    {
        return $this->request('claims/tracking-links', [], ['claim_id' => $id], true);
    }

    public function confirmation(string $id): array
    {
        return $this->request('claims/confirmation_code', ['claim_id' => $id]);
    }

    public function driver(string $id, int $pointId): array
    {
        return $this->request('driver-voiceforwarding', ['claim_id' => $id, 'point_id' => $pointId]);
    }

    private function request(string $method, array $body, array $query = [], bool $get = false): array
    {
        $token = app(YandexDeliverySettings::class)->token();
        if ($token === '') {
            throw new YandexDeliveryException('unauthorized');
        }
        $url = self::BASE.$method.($query ? '?'.http_build_query($query) : '');
        try {
            $http = Http::acceptJson()->asJson()->withToken($token)->withHeaders(['Accept-Language' => 'ru'])
                ->withOptions(['allow_redirects' => false])->connectTimeout(5)->timeout(20);
            $response = $get ? $http->get($url) : $http->post($url, $body ?: (object) []);
        } catch (ConnectionException) {
            throw new YandexDeliveryException('connection_unknown', true);
        }
        if (! $response->successful()) {
            $code = match ($response->status()) {
                401,403 => 'unauthorized',429 => 'too_many_requests',default => 'provider_rejected'
            };
            $remote = $response->json('code');
            if (in_array($remote, ['insufficient_funds', 'errors.suitable_offer_not_found', 'inappropriate_status', 'not_found', 'unknown_tracking_links'], true)) {
                $code = $remote;
            }
            throw new YandexDeliveryException($code, $response->status() >= 500 || $response->status() === 409 || $response->status() >= 300 && $response->status() < 400);
        }
        $result = $response->json();
        if (! is_array($result)) {
            throw new YandexDeliveryException('invalid_response', true);
        }

        return $result;
    }
}
