<?php

namespace App\Services\OfficeAudit;

use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class OfficeOrdersAudit
{
    public function run(OfficeAuditReport $r): void
    {
        if ($r->options->orderKind !== 'b2b') {
            $this->retail($r);
        }
        if ($r->options->orderKind !== 'retail') {
            $this->b2b($r);
        }
    }

    private function retail(OfficeAuditReport $r): void
    {
        $o = $r->options;
        $q = DB::table('orders')->whereNull('archived_at')->whereNotIn('status', ['cancelled', 'delivered', 'completed'])->orderBy('id');
        if ($o->orderId) {
            $q->where('id', $o->orderId);
        }
        $q->select(['id', 'status', 'manager_id', 'availability_confirmed_by', 'deal_control_at', 'payment_status', 'onec_posted', 'onec_deleted', 'onec_checked_at', 'onec_status_received_at', 'carrier_stage', 'carrier_check_failed_at'])
            ->selectRaw("CASE WHEN TRIM(COALESCE(assigned_to,'')) <> '' THEN 1 ELSE 0 END AS legacy_owner")
            ->selectRaw("CASE WHEN TRIM(COALESCE(deal_next_action,'')) <> '' THEN 1 ELSE 0 END AS has_next_action")
            ->selectRaw("CASE WHEN TRIM(COALESCE(onec_order_guid,'')) <> '' THEN 1 ELSE 0 END AS has_onec")
            ->selectRaw("CASE WHEN number LIKE 'DBY-%' THEN 1 ELSE 0 END AS deal_by");
        $orders = $r->read('retail_orders', $q, ['*'])->keyBy('id');
        foreach ($orders as $a) {
            $owner = $a->manager_id ?: $a->availability_confirmed_by;
            $add = fn ($code, $e, $action) => $r->add('order', $a->id, $code, ['source' => $a->deal_by ? 'deal_by' : 'retail'] + $e, $owner, $a->deal_control_at, $action);
            if (! $owner && ! $a->legacy_owner) {
                $add('order.owner_missing', [], 'Назначить ответственного штатным действием.');
            }
            if (! $a->manager_id && $a->legacy_owner) {
                $add('order.legacy_owner_unresolved', [], 'Проверить назначение из старого поля; не перехватывать заказ.');
            }
            $automatic = $a->has_onec && $a->onec_posted && ! $a->onec_deleted && in_array($a->status, ['processing', 'shipped'], true);
            if (! $automatic && (! $a->has_next_action || ! $a->deal_control_at)) {
                $add('order.control_missing', [], 'Уточнить следующий шаг и срок контроля.');
            }
            if (! $automatic && $a->deal_control_at && $a->deal_control_at <= $o->until->toDateTimeString()) {
                $add('order.control_overdue', [], 'Проверить результат предыдущего шага.');
            }
            if (! in_array($a->payment_status, ['pending', 'paid', 'partial', 'refunded', 'failed'], true)) {
                $add('order.payment_unknown', [], 'Уточнить состояние оплаты у бухгалтерии.');
            }
            if ($a->payment_status === 'failed') {
                $add('order.payment_failed', [], 'Сверить платёж с бухгалтерией без изменения статуса.');
            }
            if ($a->has_onec && ($a->onec_deleted || ! $a->onec_checked_at)) {
                $add('order.onec_unverified', ['deleted' => (bool) $a->onec_deleted], 'Проверить связь и ответ 1С после разрешения штатной проверки.');
            }
            if ($a->has_onec && $a->onec_posted && ! $a->onec_status_received_at) {
                $add('order.onec_stage_unknown', [], 'Уточнить этап 1С; проведение не подтверждает отгрузку.');
            }
            if ($a->carrier_check_failed_at) {
                $add('order.carrier_check_failed', [], 'Сверить исходную заявку перевозчика, не создавать повторную.');
            }
            if ($a->status === 'shipped' && ! $a->carrier_stage) {
                $add('order.receipt_unverified', [], 'Проверить трек или акт; не считать заказ полученным.');
            }
        }
        $items = $r->read('retail_items', DB::table('order_items')->whereIn('order_id', $orders->keys())->orderBy('id'), ['id', 'order_id', 'product_id', 'price', 'fulfillment_route', 'fulfillment_supplier_id', 'fulfillment_confirmed_at', 'fulfillment_purchase_price', 'supply_supplier_id', 'supply_purchase_price', 'supply_captured_at'], null);
        // Exactly one active matched 1C link, without variant keys. No catalog or customer text.
        $costs = $r->read('retail_onec_costs', DB::table('order_items as i')->whereIn('i.id', $items->pluck('id'))->orderBy('i.id')->select('i.id')
            ->selectRaw("(SELECT MAX(n.cost_gross) FROM integration_products p JOIN integration_sources s ON s.id=p.integration_source_id JOIN onec_items n ON LOWER(n.ref_key)=LOWER(p.external_id) WHERE p.product_id=i.product_id AND s.code='onec' AND s.is_active=1 AND p.match_status='matched' AND p.external_id NOT LIKE '%#%' AND n.deletion_mark=0 AND n.is_folder=0 AND (SELECT COUNT(*) FROM integration_products p2 JOIN integration_sources s2 ON s2.id=p2.integration_source_id WHERE p2.product_id=i.product_id AND s2.code='onec' AND s2.is_active=1 AND p2.match_status='matched')=1) AS cost"), ['*'], null)->keyBy('id');
        foreach ($items as $i) {
            $a = $orders[$i->order_id];
            $owner = $a->manager_id ?: $a->availability_confirmed_by;
            $add = fn ($code, $proof, $action) => $r->add('order', $a->id, $code, ['item_id' => $i->id] + $proof, $owner, $a->deal_control_at, $action);
            if (! $i->fulfillment_confirmed_at) {
                $add('order.item_unconfirmed', [], 'Проверить доказательство наличия и исполнения позиции.');
            }
            if ($i->fulfillment_route !== 'own_stock' && ! $i->fulfillment_supplier_id && ! $i->supply_supplier_id) {
                $add('order.supplier_unknown', [], 'Уточнить поставщика по точному SKU.');
            }
            $cost = $i->fulfillment_confirmed_at ? (float) $i->fulfillment_purchase_price : 0;
            if ($cost <= 0 && $i->supply_captured_at) {
                $cost = (float) $i->supply_purchase_price;
            }
            if ($i->fulfillment_route === 'own_stock' && $i->fulfillment_confirmed_at && (float) ($costs[$i->id]->cost ?? 0) > 0) {
                $cost = (float) $costs[$i->id]->cost;
            }
            if ($cost <= 0) {
                $add('order.cost_evidence_required', [], 'Проверить текущий источник цены, валюту и НДС. Отсутствие снимка не доказывает отсутствие себестоимости в 1С.');
            } elseif ((float) $i->price > 0) {
                $margin = round(((float) $i->price - $cost) / (float) $i->price * 100, 2);
                if ($margin < (float) config('shop.order_management.minimum_margin_percent', 10)) {
                    $add($margin < 0 ? 'order.negative_margin' : 'order.low_margin', ['margin_percent' => $margin, 'basis' => 'line_sale_vs_recorded_cost_before_order_discount_and_delivery'], 'Проверить полную экономику и согласовать цену.');
                }
            }
        }
        $returnsQuery = DB::table('order_returns');
        if ($o->orderId) {
            $returnsQuery->where('order_id', $o->orderId);
        }
        $returns = $r->read('retail_returns', $returnsQuery->whereIn('status', ['received', 'refunded'])->orderBy('id')->select(['id', 'order_id', 'status', 'received_by'])->selectRaw('CASE WHEN receipt_created_at IS NOT NULL AND receipt_sha256 IS NOT NULL THEN 1 ELSE 0 END AS has_receipt')->selectRaw("CASE WHEN TRIM(COALESCE(refund_reference,'')) <> '' THEN 1 ELSE 0 END AS has_refund_proof"), ['*']);
        foreach ($returns as $a) {
            if (! $a->has_receipt || ($a->status === 'refunded' && ! $a->has_refund_proof)) {
                $r->add('order', $a->order_id, 'return.proof_required', ['return_id' => $a->id, 'receipt_proved' => (bool) $a->has_receipt, 'refund_proved' => (bool) $a->has_refund_proof], $a->received_by, null, 'Проверить акт, продавца, оба трека и фактическую выплату бухгалтерией.');
            }
        }
        $tasks = $r->read('onec_tasks', DB::table('onec_agent_tasks')->where('subject_type', Order::class)->whereIn('subject_id', $orders->keys())->whereIn('status', ['failed', 'sending', 'queued'])->whereRaw('id = (SELECT MAX(t.id) FROM onec_agent_tasks t WHERE t.subject_type=onec_agent_tasks.subject_type AND t.subject_id=onec_agent_tasks.subject_id AND t.type=onec_agent_tasks.type AND t.created_at <= ?)', [$o->until->toDateTimeString()])->orderBy('id'), ['id', 'subject_id', 'status', 'created_at']);
        foreach ($tasks as $a) {
            if ($a->status === 'failed' || $a->created_at < $o->until->subHours(24)->toDateTimeString()) {
                $r->add('order', $a->subject_id, 'order.onec_task_attention', ['task_id' => $a->id, 'failed' => $a->status === 'failed'], null, null, 'Сверить исходное задание и ответ 1С; не ставить повторно до проверки.');
            }
        }
        $this->overdueDeliveries($r);
        if (! $o->orderId) {
            $inbox = $r->read('deal_by_inbox', DB::table('deal_by_order_inboxes')->whereIn('processing_status', ['pending', 'failed'])->orderBy('id'), ['id', 'order_id', 'processing_status']);
            foreach ($inbox as $a) {
                $r->add('deal_by_inbox', $a->id, 'deal_by.projection_unresolved', ['order_id' => $a->order_id, 'failed' => $a->processing_status === 'failed'], null, null, 'Сверить исходное событие и существующий заказ; не проектировать повторно.');
            }
        }
    }

    private function b2b(OfficeAuditReport $r): void
    {
        $q = DB::table('b2b_orders')->whereNotIn('status', ['completed', 'cancelled'])->orderBy('id');
        if ($r->options->orderId) {
            $q->where('id', $r->options->orderId);
        }
        $orders = $r->read('b2b_orders', $q, ['id', 'status', 'assigned_manager_id', 'payment_status'])->keyBy('id');
        foreach ($orders as $a) {
            if (! $a->assigned_manager_id) {
                $r->add('b2b_order', $a->id, 'b2b.owner_missing', [], null, null, 'Назначить ответственного B2B.');
            }
            if ($a->payment_status === 'overdue') {
                $r->add('b2b_order', $a->id, 'b2b.payment_overdue', [], $a->assigned_manager_id, null, 'Сверить платёж и условия отсрочки с бухгалтерией.');
            }
        }
        $items = $r->read('b2b_items', DB::table('b2b_order_items')->whereIn('b2b_order_id', $orders->keys())->orderBy('id')->select(['id', 'b2b_order_id', 'availability_status', 'checked_by', 'checked_at', 'supplier_id', 'warehouse_stock_id', 'purchase_price', 'price'])->selectRaw("CASE WHEN TRIM(COALESCE(manager_note,'')) <> '' THEN 1 ELSE 0 END AS has_reason"), ['*'], null);
        foreach ($items as $a) {
            if ($a->availability_status === 'unavailable' && $a->checked_by && $a->has_reason) {
                continue;
            }
            $add = fn ($code, $e, $action) => $r->add('b2b_order', $a->b2b_order_id, $code, ['item_id' => $a->id] + $e, $orders[$a->b2b_order_id]->assigned_manager_id, null, $action);
            if (! $a->checked_at || ! in_array($a->availability_status, ['available', 'partial'], true)) {
                $add('b2b.item_unconfirmed', [], 'Уточнить количество и наличие; не резервировать черновиком.');
            }
            if (! $a->supplier_id && ! $a->warehouse_stock_id) {
                $add('b2b.supplier_unknown', [], 'Проверить источник исполнения позиции B2B.');
            }
            if ((float) $a->purchase_price <= 0) {
                $add('b2b.cost_unknown', [], 'Подтвердить закупочную цену с валютой и налогами.');
            } elseif ((float) $a->price > 0) {
                $margin = round(((float) $a->price - (float) $a->purchase_price) / (float) $a->price * 100, 2);
                if ($margin < (float) config('shop.order_management.minimum_margin_percent', 10)) {
                    $add('b2b.margin_risk', ['margin_percent' => $margin, 'basis' => 'line_sale_vs_recorded_cost_before_order_discount_and_delivery'], 'Проверить экономику до выпуска счёта.');
                }
            }
        }
        $reserves = $r->read('b2b_reservations', DB::table('b2b_order_reservations')->whereIn('b2b_order_id', $orders->keys())->where('status', 'active')->where('expires_at', '<=', $r->options->until)->orderBy('id'), ['id', 'b2b_order_id', 'expires_at', 'reserved_by'], null);
        foreach ($reserves as $a) {
            $r->add('b2b_order', $a->b2b_order_id, 'b2b.reserve_expired', ['reservation_id' => $a->id], $a->reserved_by, $a->expires_at, 'Согласовать продление или снятие штатной операцией; аудит резерв не меняет.');
        }
    }

    /**
     * Planned delivery date has passed, but actual receipt is not proved.
     * Proof of receipt: the carrier reported «delivered», or a named CRM user closed the order by hand
     * (and the carrier does not contradict it). A 1C closure, a system status or a missing track proves nothing.
     */
    private function overdueDeliveries(OfficeAuditReport $r): void
    {
        $o = $r->options;
        $zone = (string) config('app.display_timezone', 'Europe/Minsk');
        $today = $o->until->setTimezone($zone)->startOfDay();
        $q = DB::table('orders')->whereNull('archived_at')->where('status', '<>', 'cancelled')
            ->where(fn ($q) => $q->whereNull('carrier_stage')->orWhere('carrier_stage', '<>', 'delivered'))->orderBy('id');
        if ($o->orderId) {
            $q->where('id', $o->orderId);
        }
        $closing = "h.order_id=orders.id AND h.status_to IN ('delivered','completed')";
        $q->select(['id', 'status', 'manager_id', 'availability_confirmed_by', 'planned_delivery_date', 'delivery_type', 'carrier_provider', 'carrier_stage', 'carrier_checked_at', 'carrier_check_failed_at', 'onec_posted', 'onec_deleted'])
            ->selectRaw("CASE WHEN TRIM(COALESCE(onec_order_guid,'')) <> '' THEN 1 ELSE 0 END AS has_onec")
            ->selectRaw("CASE WHEN onec_doc_status = 'Закрыт' OR onec_state = 'Закрыт' THEN 1 ELSE 0 END AS onec_closed")
            ->selectRaw("CASE WHEN TRIM(COALESCE(carrier_reference,'')) <> '' THEN 1 ELSE 0 END AS has_track")
            ->selectRaw("CASE WHEN TRIM(COALESCE(assigned_to,'')) <> '' THEN 1 ELSE 0 END AS legacy_owner")
            // The latest closing transition: by a person in the CRM, by the 1C bridge, or by the system.
            ->selectRaw("(SELECT CASE WHEN COALESCE(h.comment,'') LIKE 'По 1С%' THEN 'onec' WHEN h.user_id IS NOT NULL THEN 'manual' ELSE 'system' END FROM order_status_history h WHERE $closing AND h.id = (SELECT MAX(h2.id) FROM order_status_history h2 WHERE h2.order_id=orders.id AND h2.status_to IN ('delivered','completed'))) AS closed_by");
        $rows = $r->read('retail_overdue_deliveries', $q, ['*'], 'planned_delivery_date', [$o->since->setTimezone($zone)->toDateString(), $today->toDateString()]);
        foreach ($rows as $a) {
            $closed = in_array($a->status, ['delivered', 'completed'], true);
            $carrier = $a->carrier_stage;
            $reason = match (true) {
                $closed && $a->closed_by === 'manual' && in_array($carrier, ['created', 'attention', 'accepted', 'transit', 'ready'], true) => 'crm_closed_but_carrier_not_delivered',
                $closed && $a->closed_by === 'manual' => null,
                $carrier === 'attention' => 'carrier_attention',
                in_array($carrier, ['created', 'accepted', 'transit', 'ready'], true) => 'carrier_not_delivered',
                $closed && ($a->closed_by === 'onec' || $a->onec_closed) => 'onec_closed_without_receipt',
                $closed => 'crm_closed_without_receipt',
                $a->delivery_type === 'pickup' => 'pickup_not_confirmed',
                default => 'no_delivery_evidence',
            };
            if ($reason === null) {
                continue;
            }
            $planned = CarbonImmutable::parse(substr((string) $a->planned_delivery_date, 0, 10), $zone);
            $owner = $a->manager_id ?: $a->availability_confirmed_by;
            $r->add('order', $a->id, 'order.delivery_overdue', [
                'reason' => $reason,
                'planned_delivery_date' => $planned->toDateString(),
                'days_overdue' => (int) $planned->diffInDays($today),
                'delivery_type' => $a->delivery_type,
                'owner_source' => $owner ? ($a->manager_id ? 'manager' : 'availability_confirmed_by') : ($a->legacy_owner ? 'legacy_text_unresolved' : 'none'),
                'crm' => ['status' => $a->status, 'closed_by' => $closed ? ($a->closed_by ?? 'no_history') : null],
                'onec' => ['linked' => (bool) $a->has_onec, 'posted' => (bool) $a->onec_posted, 'deleted' => (bool) $a->onec_deleted, 'closed' => (bool) $a->onec_closed],
                'carrier' => ['provider' => $a->carrier_provider, 'stage' => $carrier, 'tracked' => (bool) $a->has_track, 'checked_at' => $a->carrier_checked_at, 'check_failed' => (bool) $a->carrier_check_failed_at],
            ], $owner, $planned->toDateString(), self::DELIVERY_ACTIONS[$reason]);
        }
    }

    private const DELIVERY_ACTIONS = [
        'crm_closed_but_carrier_not_delivered' => 'Сверить ручное закрытие в CRM со статусом перевозчика; статус не менять до сверки.',
        'carrier_attention' => 'Выяснить у перевозчика причину проблемы и согласовать с клиентом новую дату; повторную заявку не создавать.',
        'carrier_not_delivered' => 'Проверить у перевозчика, где груз, и записать новую плановую дату; повторную заявку не создавать.',
        'onec_closed_without_receipt' => 'Закрытие в 1С не подтверждает вручение: найти трек, акт или подтверждение клиента.',
        'crm_closed_without_receipt' => 'Статус закрыт без ручного подтверждения: найти трек, акт или подтверждение клиента.',
        'pickup_not_confirmed' => 'Уточнить, забрал ли клиент заказ; при переносе записать новую дату самовывоза.',
        'no_delivery_evidence' => 'Уточнить фактический исход: перевозчик, трек или подтверждение клиента; отсутствие трека не означает недоставку.',
    ];
}
