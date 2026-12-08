<?php

namespace App\Services\Orders;

use App\Models\OneCAgentTask;
use App\Models\OneCOrderProfile;
use App\Models\Order;
use Illuminate\Validation\ValidationException;

class CustomerReturnSeller
{
    public function resolve(Order $order): array
    {
        // Сохранённая успешная отправка отражает организацию именно этой продажи.
        // Текущая схема могла быть изменена после оформления заказа.
        foreach (OneCAgentTask::query()->where('subject_type', $order->getMorphClass())
            ->where('subject_id', $order->id)->where('type', 'onec_order')
            ->where('status', OneCAgentTask::DONE)->latest('id')->get() as $task) {
            $organization = data_get($task->payload, 'body.Организация_Key');
            if (filled($organization)) {
                return $this->details((string) $organization, 'task:'.$task->id);
            }
        }
        $profile = $order->onec_profile_id ? OneCOrderProfile::find($order->onec_profile_id) : null;
        $organization = data_get($profile?->header, 'Организация_Key');
        if (filled($organization) && $profile?->document === OneCOrderProfile::CUSTOMER_ORDER) {
            return $this->details((string) $organization, 'profile:'.$profile->id);
        }

        throw ValidationException::withMessages(['return_request' => 'Не определён продавец по продаже в 1С. Проверьте организацию и схему заказа перед оформлением акта.']);
    }

    public function description(Order $order): string
    {
        try {
            $seller = $this->resolve($order);

            return 'Продавец по продаже в 1С: '.$seller['short_name'].', УНП '.$seller['unp'].'. Сверьте с документами исходной оплаты.';
        } catch (ValidationException) {
            return 'Продавец не определён. Перед оформлением акта проверьте организацию и схему продажи в 1С.';
        }
    }

    private function details(string $organization, string $source): array
    {
        $organization = strtolower(trim($organization));
        $seller = config('legal.return_sellers.'.$organization);
        if (! is_array($seller) || blank($seller['name'] ?? null) || blank($seller['unp'] ?? null) || blank($seller['address'] ?? null)) {
            throw ValidationException::withMessages(['return_request' => 'Для организации продажи не настроены реквизиты продавца. Передайте администратору организацию из 1С; акт не сохранён.']);
        }

        return $seller + ['organization_key' => $organization, 'source' => $source];
    }
}
