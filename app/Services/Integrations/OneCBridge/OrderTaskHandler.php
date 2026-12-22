<?php

namespace App\Services\Integrations\OneCBridge;

use App\Filament\Resources\CommercialDocuments\CommercialDocumentResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\CommercialDocument;
use App\Models\OneCAgentTask;
use App\Models\OneCOrderProfile;
use App\Models\Order;
use Illuminate\Support\Str;

/**
 * «Заказ клиента» in 1C: the agent first looks for an order with the same «номер по данным клиента» (an order never
 * goes twice), otherwise creates it UNPOSTED from the document the site prepared.
 */
class OrderTaskHandler implements OneCAgentTaskHandler
{
    public const TYPE = 'onec_order';

    public function label(): string
    {
        return 'Заказ клиента';
    }

    public function lines(OneCAgentTask $task): array
    {
        if ($key = data_get($task->payload, 'number_only')) {
            $invoice = $task->subject;
            if (! $invoice instanceof CommercialDocument || ! Str::isUuid($key) || $key !== $invoice->onec_invoice_guid
                || ! ($task->payload['invoice'] ?? false)) {
                throw new \DomainException('Связь заказа со счётом изменилась.');
            }

            return ['number-only|'.$key.'|'.OneCInvoiceExport::clientNumber($invoice).'|'.$invoice->total];
        }
        $lines = ['order|'.$task->subject_id];
        if (data_get($task->payload, 'live_supply')) {
            $lines[] = 'supply|live';
        }
        if ($find = data_get($task->payload, 'find')) {
            $lines[] = 'find|'.$find;
        }
        if (data_get($task->payload, 'load')) {
            $lines[] = $task->subject instanceof CommercialDocument ? 'mode|number-then-agree' : 'mode|load';
        }
        $lines[] = 'body|'.base64_encode(json_encode(data_get($task->payload, 'body'), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));

        return $lines;
    }

    public function claimed(OneCAgentTask $task): void
    {
        if ($task->subject instanceof CommercialDocument) {
            return;
        }
        $payload = $task->payload;
        $status = data_get($payload, 'body.Статус');
        $supportedStatus = OneCOrderProfiles::exportStatus($status);
        if ($status !== $supportedStatus) {
            $payload['body']['Статус'] = $supportedStatus;
            $task->forceFill(['payload' => $payload])->save();
        }
    }

    public function finished(OneCAgentTask $task, array $result): ?string
    {
        $order = $task->subject;
        if ($order instanceof CommercialDocument) {
            if (! $result['ok']) {
                return null;
            }
            $key = strtolower((string) ($result['data']['document_key'] ?? ''));
            if (! Str::isUuid($key)) {
                throw new \DomainException('1С не вернула корректный ключ счёта.');
            }
            $number = trim((string) ($result['data']['document_number'] ?? ''));
            if ($original = data_get($task->payload, 'number_only')) {
                if ($key !== $original || $order->onec_invoice_guid !== $key || $number === '') {
                    throw new \DomainException('Номер связанного заказа не подтверждён.');
                }
                $order->forceFill(['onec_invoice_number' => $number])->saveQuietly();
                app(OneCInvoiceSync::class)->enqueue($order, $task->creator);

                return 'Подтверждён номер заказа 1С '.$number.' (не проведён)';
            }
            $order->forceFill(['onec_invoice_guid' => $key, 'onec_invoice_number' => $number,
                'onec_invoice_state' => isset($task->payload['invoice_item_ids']) ? ['item_ids' => $task->payload['invoice_item_ids'], 'expected' => $task->payload['body']] : $order->onec_invoice_state,
                'onec_invoice_exported_at' => now()])->saveQuietly();
            app(OneCInvoiceSync::class)->enqueue($order, $task->creator);

            return 'Счёт: заказ клиента 1С '.($number ?: 'без номера · '.$key).' (не проведён)';
        }
        if (! $order instanceof Order) {
            return null;
        }
        if (! $result['ok']) {
            // 1C refused the order in its write handler without a reason: the same order goes again as a draft.
            if (str_contains((string) $result['error'], 'ПриЗаписи') && ($next = app(OneCOrderExport::class)->retryAsDraft($task))) {
                return '1С не приняла заказ — отправляю черновиком (задача №'.$next->id.')';
            }

            return null;
        }
        // The variant that passed is kept in the scheme: the next orders go with it at once.
        $variant = (int) data_get($task->payload, 'variant', 0);
        $profile = OneCOrderProfile::query()->find(data_get($task->payload, 'profile_id'));
        $draft = (bool) data_get($task->payload, 'load');
        if ($profile && ($variant > (int) ($profile->meta['variant'] ?? 0) || ($draft && ! ($profile->meta['load_mode'] ?? false)))) {
            $profile->forceFill(['meta' => array_merge((array) $profile->meta, ['variant' => max($variant, (int) ($profile->meta['variant'] ?? 0)),
                'load_mode' => $draft || (bool) ($profile->meta['load_mode'] ?? false)])])->save();
        }
        $number = (string) ($result['data']['document_number'] ?? '');
        $key = strtolower((string) ($result['data']['document_key'] ?? ''));
        $existed = ($result['data']['existed'] ?? '') === '1';
        $order->forceFill([
            'onec_order_guid' => $key ?: null, 'onec_order_number' => $number ?: null, 'onec_exported_at' => now(),
            'onec_profile_id' => data_get($task->payload, 'profile_id'),
            'onec_doc_status' => data_get($task->payload, 'body.Статус'), 'onec_posted' => false, 'onec_deleted' => false,
            'onec_match_guid' => null, 'onec_match_number' => null, 'onec_match_reasons' => null,
        ])->save();
        app(OneCPostingReminder::class)->sync($order);
        $order->managerComments()->create([
            'user_id' => $task->created_by,
            'author_name' => 'Мост 1С',
            'body' => ($existed ? 'Заказ уже был в 1С: ' : 'Создан заказ клиента в 1С: ').($number ?: $key)
                .($draft && ! $existed ? ' — черновиком: откройте его в 1С и проведите, 1С дозаполнит и проверит.' : ' (не проведён).'),
        ]);

        return self::summary($order, $existed).($draft ? ' · черновиком: проведите в 1С' : '').($variant > 0 ? ' · упрощённый вариант '.$variant : '');
    }

    public static function summary(Order $order, bool $existed = false): string
    {
        $state = match (true) {
            (bool) $order->onec_deleted => 'помечен на удаление',
            (bool) $order->onec_posted => 'проведён',
            default => 'не проведён',
        };
        $status = OneCOrderProfiles::STATUSES[$order->onec_doc_status] ?? $order->onec_doc_status;

        return 'Заказ 1С '.($order->onec_order_number ?: 'создан').($existed ? ' (уже был в 1С)' : '').', '.$state.($status ? ', '.mb_strtolower($status) : '');
    }

    public function requeued(OneCAgentTask $task): void {}

    public function cancelled(OneCAgentTask $task): void {}

    public function url(OneCAgentTask $task): ?string
    {
        if ($task->subject instanceof CommercialDocument) {
            return CommercialDocumentResource::getUrl('view', ['record' => $task->subject_id]);
        }

        return $task->subject_id ? OrderResource::getUrl('view', ['record' => $task->subject_id]) : null;
    }
}
