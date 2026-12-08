<?php

namespace App\Services\Shipping;

use RuntimeException;

class YandexDeliveryException extends RuntimeException
{
    public function __construct(public readonly string $providerCode = 'provider_unavailable', public readonly bool $uncertain = false)
    {
        parent::__construct(match ($providerCode) {
            'unauthorized' => 'Яндекс не разрешил доступ. Проверьте подключение и токен.',
            'inappropriate_status', 'not_found', 'unknown_tracking_links' => 'Эти сведения пока недоступны на текущем этапе доставки. Обновите статус заявки.',
            'insufficient_funds' => 'На корпоративном балансе недостаточно средств.',
            'errors.suitable_offer_not_found' => 'Яндекс не нашёл доступного предложения для этого маршрута и груза.',
            'too_many_requests' => 'Яндекс ограничил частоту запросов. Повторите позже.',
            default => $uncertain ? 'Яндекс не подтвердил результат. Не создавайте другую заявку: обновите статус или повторите получение результата этой заявки.' : 'Яндекс не выполнил запрос. Проверьте маршрут и параметры, затем обновите статус.',
        });
    }
}
