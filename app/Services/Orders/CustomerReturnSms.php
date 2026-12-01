<?php

namespace App\Services\Orders;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Services\SmsByClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class CustomerReturnSms
{
    public function __construct(private CustomerReturnAccess $access, private SmsByClient $sms) {}

    public function send(Order $order): void
    {
        abort_unless(OrderResource::canEdit($order), 403);
        $order->refresh();
        $phone = $this->access->phone($order->customer_phone);
        if (! $this->access->canShare($order) || ! $phone) {
            throw new RuntimeException('Для СМС нужен полученный заказ Европочты с телефоном покупателя.');
        }
        if (! $this->sms->configuredForSms()) {
            throw new RuntimeException('Отправка СМС не настроена.');
        }
        $message = 'KOTLOV: Возврат '.$this->access->shortManagerLink($order);
        if (mb_strlen($message, 'UTF-8') > 70) {
            throw new RuntimeException('Ссылка не помещается в одну СМС. Скопируйте её для ручной отправки.');
        }
        if (! Cache::add('customer-return-sms:'.$order->id, true, now()->addMinutes(5))) {
            throw new RuntimeException('Ссылка уже отправлялась недавно. Проверьте историю заказа.');
        }

        try {
            $id = $this->sms->sendSms($phone, (string) config('services.sms_by.alphaname_id'), $message);
        } catch (RuntimeException) {
            throw new RuntimeException('SMS.BY не подтвердил отправку. Перед повтором проверьте журнал SMS.BY.');
        }
        DB::table('order_status_sms')->insertOrIgnore([
            'order_id' => $order->id, 'event_key' => 'return:'.substr(hash('sha256', $id), 0, 25),
            'order_status' => 'customer_return', 'message' => 'KOTLOV: ссылка для оформления возврата',
            'state' => 'accepted', 'sms_id' => $id, 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
