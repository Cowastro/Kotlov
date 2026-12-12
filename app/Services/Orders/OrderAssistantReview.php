<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\User;
use App\Services\Integrations\OneCBridge\OneCOrderMatcher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Internal work on the existing order, not a second order/workflow or fulfillment confirmation. */
final class OrderAssistantReview
{
    public function blocker(Order $order): ?string
    {
        if (! config('order_assistant.enabled') || ! config('order_assistant.start_at') || (int) config('order_assistant.after_order_id') < 1) {
            return 'Разбор веб-заказов выключен.';
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', (string) config('order_assistant.start_at'))) {
            return 'Нужна абсолютная граница времени с часовым поясом.';
        }
        try {
            $start = CarbonImmutable::parse(config('order_assistant.start_at'));
        } catch (\Throwable) {
            return 'Не задана безопасная граница запуска.';
        }
        if ($start->isFuture() || ! $order->created_at || $order->created_at->lt($start)
            || $order->id <= (int) config('order_assistant.after_order_id') || $order->created_at->gt(now())) {
            return 'Заказ вне новой границы запуска.';
        }
        if ($order->intake_channel !== 'web_checkout' || $order->dealByInbox()->exists() || $order->integrationDeliveries()->exists()
            || $order->is_internal || $order->archived_at || ! in_array($order->status, ['new', 'checking'], true)) {
            return 'Только свежий открытый заказ сайта; внешние каналы исключены.';
        }
        if (($order->assistant_review['state'] ?? null) === 'handed_to_human') {
            return 'Разбор передан человеку. Автоматически не возобновляется.';
        }
        if ($order->manager_id || filled($order->assigned_to) || $order->availability_confirmed_by) {
            return 'Заказ уже взял сотрудник. Ассистент остановлен.';
        }
        if ($order->onec_order_guid || $order->availability_confirmed_at || $order->customer_notified_at
            || $order->items()->whereNotNull('fulfillment_confirmed_at')->exists()
            || $order->supplierOrderRequests()->exists()) {
            return 'По заказу уже начаты подтверждённые действия.';
        }

        return null;
    }

    public function prepare(int $orderId, User $actor): array
    {
        return DB::transaction(function () use ($orderId, $actor) {
            $order = Order::lockForUpdate()->findOrFail($orderId);
            $actor = $actor->fresh();
            if (! $actor?->is_active || ! $actor->isManager()) {
                throw new RuntimeException('Нужен действующий сотрудник CRM.');
            }
            app(OrderManagerAccess::class)->assertCanManage($order, $actor);
            if ($reason = $this->blocker($order)) {
                throw new RuntimeException($reason);
            }
            $assistant = User::where('service_key', 'ai_order_manager')->where('role', 'client')->where('is_active', false)->first();
            if (! $assistant) {
                throw new RuntimeException('Служебная учётная запись не настроена. Её вход не включаем.');
            }
            $items = $order->items()->with('product')->orderBy('id')->lockForUpdate()->get();
            if ($items->isEmpty()) {
                throw new RuntimeException('В заказе нет позиций.');
            }
            $evidence = new OrderAssistantEvidence;
            $rows = [];
            $remaining = [];
            foreach ($items as $item) {
                $row = $evidence->read($item);
                $pool = $row['supplier_id'].':'.$row['supplier_article'].':'.$row['source'];
                $qty = (float) $item->quantity;
                $available = $row['free_quantity'];
                if (! is_finite($qty) || $qty <= 0) {
                    $row['reason'] = 'ordered_quantity_invalid';
                    $available = null;
                }
                if ($available !== null) {
                    $remaining[$pool] ??= $available;
                    $available = min($qty, $remaining[$pool]);
                    $remaining[$pool] -= $available;
                }
                $state = $row['reason'] ? 'needs_source' : ($available >= $qty ? 'covered_by_source' : 'shortage');
                $question = match ($row['reason']) {
                    'absent_in_file' => 'Подтвердите наличие '.$qty.' '.$row['unit'].' артикула '.$row['supplier_article'].': строки нет в последней загрузке.',
                    'unit_requires_review' => 'Подтвердите единицу измерения и соответствие количества по точному артикулу.',
                    'exact_link_required' => 'Подтвердите точную связь артикула '.$row['supplier_article'].' с карточкой '.$item->product_sku.'. Совпадения названия недостаточно.',
                    'ambiguous_supplier' => 'Выберите подтверждённую связь точного товара с фактическим поставщиком; несколько источников не объединяем.',
                    'source_required', 'applied_source_unavailable', 'source_hash_mismatch' => 'Укажите действующий проверяемый источник свободного остатка для '.$item->product_sku.' у '.$row['supplier_name'].'.',
                    'source_stale' => 'Получите актуальное свободное количество по артикулу '.$row['supplier_article'].': источник от '.$row['source_date'].' устарел.',
                    'quantity_unknown' => 'Уточните свободное количество по артикулу '.$row['supplier_article'].': в источнике нет числа.',
                    default => $state === 'covered_by_source'
                        ? 'Сверить резерв и уже созданный заказ в 1С перед подтверждением клиенту.'
                        : 'Подтвердите свободное количество и срок недостающей поставки по точному артикулу.',
                };
                $rows[] = $row + ['item_id' => $item->id, 'sku' => $item->product_sku, 'name' => $item->product_name,
                    'requested_quantity' => $qty, 'covered_quantity' => $available, 'missing_quantity' => $available === null ? null : $qty - $available,
                    'state' => $state, 'next_step' => $question, 'internal_draft' => $question];
            }
            $inputHash = hash('sha256', $items->map(fn ($i) => [$i->id, $i->product_id, $i->product_sku, $i->quantity, $i->supplier_product_id, $i->supply_supplier_id])->toJson());
            $candidates = array_map(fn ($c) => ['id' => $c['ref']->ref_key, 'number' => $c['ref']->data['number'] ?? null,
                'date' => $c['ref']->code, 'observed_at' => $c['ref']->updated_at?->toIso8601String()],
                app(OneCOrderMatcher::class)->candidates($order));
            $data = ['inputs_hash' => $inputHash, 'onec_candidates' => $candidates, 'rows' => $rows, 'onec_check' => 'Полнота поиска документов 1С и резерв этого заказа не подтверждены. Используйте существующую проверку перед дальнейшими действиями.',
                'next_step' => 'Проверить исключения по поставщикам; согласовать дальнейшие действия. Клиенту наличие не подтверждено.'];
            $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
            $old = $order->assistant_review;
            if (($old['fingerprint'] ?? null) === $hash && ($old['owner_id'] ?? null) === $assistant->id && ($old['state'] ?? null) === 'review_required') {
                return $old;
            }
            // Recheck ownership immediately before saving, under the same order lock.
            if ($reason = $this->blocker($order->fresh())) {
                throw new RuntimeException($reason);
            }
            $review = $data + ['owner_id' => $assistant->id, 'state' => 'review_required', 'version' => (int) ($old['version'] ?? 0) + 1,
                'fingerprint' => $hash, 'prepared_at' => now()->toIso8601String(), 'requested_by' => $actor->id];
            $order->setAttribute('assistant_review', $review);
            // Do not invoke Order observers/status transitions, notifications or touch order progress timestamps.
            DB::table('orders')->where('id', $order->id)->update(['assistant_review' => $order->getAttributes()['assistant_review']]);

            return $order->fresh()->assistant_review;
        }, 3);
    }

    public function read(Order $order, User $actor): ?array
    {
        $actor = $actor->fresh();
        if (! $actor?->is_active || ! $actor->isManager()) {
            return null;
        }
        $order = $order->fresh();
        $review = $order->assistant_review;
        if (! $review) {
            return null;
        }
        $inputHash = hash('sha256', $order->items()->orderBy('id')->get()->map(fn ($i) => [$i->id, $i->product_id, $i->product_sku, $i->quantity, $i->supplier_product_id, $i->supply_supplier_id])->toJson());
        $servicePresent = User::whereKey($review['owner_id'] ?? 0)->where('service_key', 'ai_order_manager')->where('role', 'client')->where('is_active', false)->exists();
        $review['active'] = $servicePresent && $this->blocker($order) === null && ($review['inputs_hash'] ?? null) === $inputHash;
        $review['stop_reason'] = $review['active'] ? null : ($this->blocker($order) ?: (! $servicePresent ? 'Служебный исполнитель недоступен.' : 'Состав заказа изменился. Нужен новый внутренний разбор.'));

        return $review;
    }
}
