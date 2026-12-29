<?php

namespace App\Services\Integrations\OneCBridge;

use App\Models\OneCAgentTask;
use App\Models\OneCOrderProfile;
use App\Models\OneCReference;
use App\Models\OneCSupplierOrder;
use App\Models\Order;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Orders\OrderItemFulfillmentPicker;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * «Заказ поставщику» in 1C for the lines of a customer order bought from a supplier: one per supplier, made after a
 * real 1C supplier order (organization, warehouse, VAT, payment terms), the supplier and its contract found in 1C by
 * УНП, the lines at the purchase prices of the order. Created unposted; 1C items are never created from here.
 */
class OneCSupplierOrderExport
{
    public const ENTITY = 'Document_ЗаказПоставщику';

    public const PLACEHOLDER_PRICE = 1.0;

    /** Routes of order lines bought from a supplier. */
    public const ROUTES = ['supplier_purchase', 'direct_supplier'];

    public function __construct(
        private readonly OneCOrderExport $orders,
        private readonly OneCReferences $refs,
        private readonly OneCAgentTasks $tasks,
        private readonly OrderItemFulfillmentPicker $picker,
    ) {}

    /**
     * @return array<int, array{supplier: Supplier, lines: list<array<string, mixed>>, total: float, tax_id: string,
     *     counterparty: ?OneCReference, record: ?OneCSupplierOrder}> supplier id => what goes to that supplier
     */
    public function groups(Order $order): array
    {
        $order->loadMissing('items.fulfillmentSupplier.crmCounterparty');
        $lines = collect($this->orders->lines($order))->keyBy(fn (array $l): int => $l['item']->id);
        $groups = [];
        foreach ($order->items as $item) {
            if (! in_array($item->fulfillment_route, self::ROUTES, true) || ! $item->fulfillment_supplier_id || ! $item->fulfillmentSupplier) {
                continue;
            }
            $line = $lines->get($item->id);
            if (! $line) {
                continue;
            }
            $line['purchase_price'] = $this->picker->supplierPrice($item, (int) $item->fulfillment_supplier_id);
            // Unknown cost stays unknown on the site; only the unposted 1C draft gets a provisional price.
            $line['price_is_placeholder'] = $line['purchase_price'] === null;
            $id = (int) $item->fulfillment_supplier_id;
            $groups[$id] ??= ['supplier' => $item->fulfillmentSupplier, 'lines' => [], 'total' => 0.0,
                'tax_id' => trim((string) $item->fulfillmentSupplier->crmCounterparty?->unp), 'counterparty' => null, 'record' => null];
            $groups[$id]['lines'][] = $line;
            $groups[$id]['total'] += ($line['purchase_price'] ?? self::PLACEHOLDER_PRICE) * $line['qty'];
        }
        foreach ($groups as $id => &$group) {
            $group['counterparty'] = $this->supplierCounterparty($group['supplier']);
            $group['record'] = OneCSupplierOrder::query()->where('order_id', $order->id)->where('supplier_id', $id)->first();
        }

        return $groups;
    }

    private function supplierCounterparty(Supplier $supplier): ?OneCReference
    {
        $crm = $supplier->crmCounterparty;
        $taxId = trim((string) $crm?->unp);
        $key = strtolower(trim((string) $crm?->external_1c_id));
        if (Str::isUuid($key) && $key !== OneCReferences::ZERO) {
            $linked = $this->refs->find('counterparty', $key);

            return $linked && ! $linked->deletion_mark && ($taxId === '' || $taxId === trim((string) $linked->inn))
                ? $linked : null;
        }
        if ($taxId !== '') {
            return $this->orders->counterpartyByTaxId($taxId);
        }

        // Reuse a manual choice only after 1C has confirmed the posted supplier order.
        $keys = OneCSupplierOrder::query()->where('supplier_id', $supplier->id)
            ->where('onec_posted', true)->where('onec_deleted', false)
            ->whereNotNull('onec_order_guid')->where('onec_order_guid', '!=', OneCReferences::ZERO)
            ->whereNotNull('counterparty_key')->distinct()->limit(2)->pluck('counterparty_key');
        if ($keys->count() !== 1 || ! Str::isUuid($keys->first()) || $keys->first() === OneCReferences::ZERO) {
            return null;
        }
        $linked = $this->refs->find('counterparty', $keys->first());

        return $linked && ! $linked->deletion_mark ? $linked : null;
    }

    public function singleContract(?string $counterparty, ?string $organization): ?string
    {
        if (! $counterparty || ! $organization) {
            return null;
        }
        $contracts = $this->orders->contracts($counterparty, strtolower($organization));

        return count($contracts) === 1 ? array_key_first($contracts) : null;
    }

    /** @return array<int, string> */
    public function profiles(): array
    {
        return OneCOrderProfile::query()->where('document', OneCOrderProfile::SUPPLIER_ORDER)->where('is_active', true)
            ->orderByDesc('is_default')->orderBy('sort')->orderBy('id')->pluck('name', 'id')->all();
    }

    /** Already in 1C (or on its way there): this supplier is not ordered from again for this order. */
    public static function sent(?OneCSupplierOrder $record): bool
    {
        return $record !== null && ($record->status === OneCSupplierOrder::QUEUED || ($record->onec_order_guid && ! $record->onec_deleted));
    }

    public function pendingCount(Order $order): int
    {
        return collect($this->groups($order))->reject(fn (array $group): bool => self::sent($group['record']))->count();
    }

    /** @return list<array{label: string, posted: bool, pending: bool}> */
    public function sentStatuses(Order $order): array
    {
        $statuses = [];
        foreach ($this->groups($order) as $group) {
            $document = $group['record'];
            if (! self::sent($document)) {
                continue;
            }

            $label = $group['supplier']->name.' · ';
            if ($document->status === OneCSupplierOrder::QUEUED) {
                $label .= 'Заказ в очереди на отправку в 1С';
            } else {
                $label .= 'Заказ отправлен в 1С'.($document->onec_order_number ? ' · '.$document->onec_order_number : '')
                    .($document->onec_posted ? ' · проведён' : ' · ожидает проведения');
            }

            $statuses[] = ['label' => $label, 'posted' => $document->onec_posted === true,
                'pending' => $document->status === OneCSupplierOrder::QUEUED];
        }

        return $statuses;
    }

    public function canPrepare(Order $order): bool
    {
        return in_array($order->status, ['confirmed', 'processing'], true)
            && ! $order->archived_at && $order->hasConfirmedFulfillmentForAllItems();
    }

    /** @return list<string> */
    public function problems(array $group, ?OneCOrderProfile $profile, ?string $counterparty): array
    {
        $problems = [];
        if (! $profile) {
            $problems[] = 'нет схемы заказа поставщику — создайте её в «Схемы заказов 1С» по образцу заказа поставщику из 1С';
        }
        if (! $counterparty) {
            $problems[] = 'не выбран контрагент 1С: найдите и выберите существующего поставщика в поле «Поставщик в 1С»';
        }
        foreach ($group['lines'] as $line) {
            if ($line['problem']) {
                $problems[] = '«'.$line['name'].'»: '.$line['problem'];
            }
        }
        if (self::sent($group['record'])) {
            $problems[] = 'заказ поставщику уже '.($group['record']->onec_order_number ? 'есть в 1С: '.$group['record']->onec_order_number : 'отправлен в 1С');
        }

        return $problems;
    }

    /** @return array<string, mixed> the «Заказ поставщику» for OData */
    public function body(Order $order, array $group, OneCOrderProfile $profile, string $counterparty, ?string $contract, bool $pricesWithVat): array
    {
        $meta = $profile->meta ?? [];
        $has = fn (string $key): bool => in_array($key, (array) ($meta['keys'] ?? []), true);
        $now = now('Europe/Minsk')->format('Y-m-d\TH:i:s');
        $doc = collect($profile->header)->except(['ИдентификаторПлатежа', 'МаксимальныйКодСтроки', 'Назначение_Key'])->all();
        $doc['Date'] = $now;
        $doc['Контрагент_Key'] = $counterparty;
        $doc['Партнер_Key'] = $this->refs->find('counterparty', $counterparty)?->owner_key ?: ($doc['Партнер_Key'] ?? OneCReferences::ZERO);
        $doc['Договор_Key'] = $contract ?: OneCReferences::ZERO;
        // When the goods come: today + the longest delivery time of the lines (3 days when unknown). 1C lists supplier
        // orders by it; an empty one puts the order among old ones and leaves «Желаемая дата поступления» blank.
        $days = (int) collect($group['lines'])->map(fn (array $l): int => (int) $l['item']->supply_delivery_days)->max();
        $arrive = now('Europe/Minsk')->startOfDay()->addDays($days > 0 ? $days : 3)->format('Y-m-d\TH:i:s');
        foreach (['ЖелаемаяДатаПоступления', 'ДатаПоступления'] as $key) {
            if ($has($key)) {
                $doc[$key] = $arrive;
            }
        }
        if (in_array('ДатаСогласования', (array) ($meta['dates'] ?? []), true)) {
            $doc['ДатаСогласования'] = $now;
        }
        $doc['Комментарий'] = 'Под заказ клиента kotlov.by №'.$order->number.($order->onec_order_number ? ' (1С: '.$order->onec_order_number.')' : '');
        $unknownPrices = collect($group['lines'])->filter(fn (array $line): bool => $line['purchase_price'] === null);
        if ($unknownPrices->isNotEmpty()) {
            $doc['Комментарий'] .= "\nЗакупочная цена не указана. Условная цена 1 BYN с НДС за единицу: "
                .$unknownPrices->pluck('name')->implode('; ').'. Замените условные цены фактическими перед проведением.';
        }
        $doc['Posted'] = false;

        $withVat = (bool) ($doc['ЦенаВключаетНДС'] ?? false);
        $rate = $this->refs->vatRate($profile->row_defaults['СтавкаНДС_Key'] ?? null);
        $rowKeys = (array) ($meta['row_keys'] ?? []);
        $rows = [];
        $grossTotal = 0.0;
        $vatTotal = 0.0;
        foreach (array_values($group['lines']) as $i => $line) {
            $n = $i + 1;
            $gross = $line['purchase_price'] === null
                ? round(self::PLACEHOLDER_PRICE * $line['qty'], 2)
                : round((float) $line['purchase_price'] * $line['qty'] * ($pricesWithVat ? 1 : 1 + $rate), 2);
            $vat = round($gross * $rate / (1 + $rate), 2);
            $sum = $withVat ? $gross : round($gross - $vat, 2);
            $row = array_merge((array) $profile->row_defaults, [
                'LineNumber' => (string) $n, 'Номенклатура_Key' => $line['key'],
                'Характеристика_Key' => $line['characteristic'] ?: OneCReferences::ZERO,
                'КоличествоУпаковок' => $line['qty'], 'Количество' => $line['qty'],
                'Цена' => round($sum / max($line['qty'], 0.001), 2), 'Сумма' => $sum, 'СуммаНДС' => $vat, 'СуммаСНДС' => $gross,
                'Склад_Key' => $doc['Склад_Key'] ?? OneCReferences::ZERO, 'Отменено' => false,
            ]);
            foreach (['КодСтроки' => $n, 'ИдентификаторСтроки' => (string) Str::uuid(), 'ДатаПоступления' => $arrive] as $key => $value) {
                if (in_array($key, $rowKeys, true)) {
                    $row[$key] = $value;
                }
            }
            $rows[] = $row;
            $grossTotal += $gross;
            $vatTotal += $vat;
        }
        $doc['Товары'] = $rows;
        $doc['СуммаДокумента'] = round($grossTotal, 2);
        if ($has('МаксимальныйКодСтроки')) {
            $doc['МаксимальныйКодСтроки'] = count($rows);
        }
        if ($profile->payment_stage) {
            $stage = array_merge($profile->payment_stage, ['LineNumber' => '1']);
            foreach (['ДатаПлатежа' => $now, 'ПроцентПлатежа' => 100, 'СуммаПлатежа' => round($grossTotal, 2), 'СуммаНДС' => round($vatTotal, 2)] as $key => $value) {
                if (in_array($key, (array) ($meta['payment_keys'] ?? []), true)) {
                    $stage[$key] = $value;
                }
            }
            $doc['ЭтапыГрафикаОплаты'] = [$stage];
        }

        return $doc;
    }

    /** @param array{profile_id: mixed, counterparty: ?string, contract: ?string, prices_with_vat: bool} $form */
    public function enqueue(Order $order, int $supplierId, array $form, ?User $user): OneCAgentTask
    {
        return DB::transaction(function () use ($order, $supplierId, $form, $user): OneCAgentTask {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $locked->setRelation('items', $locked->items()->lockForUpdate()->get());

            return $this->enqueueLocked($locked, $supplierId, $form, $user);
        });
    }

    private function enqueueLocked(Order $order, int $supplierId, array $form, ?User $user): OneCAgentTask
    {
        if (! $this->canPrepare($order)) {
            throw new DomainException('Сначала подтвердите заказ и исполнение каждой позиции.');
        }
        $group = $this->groups($order)[$supplierId] ?? throw new DomainException('У поставщика нет позиций в этом заказе.');
        if ($group['supplier']->code === 'sanbusinessgroup') {
            throw new DomainException('Для закупки выберите внешнего поставщика.');
        }
        $profile = OneCOrderProfile::query()->where('document', OneCOrderProfile::SUPPLIER_ORDER)->where('is_active', true)->find($form['profile_id'] ?? null);
        $counterparty = strtolower((string) ($form['counterparty'] ?? '')) ?: $group['counterparty']?->ref_key;
        $problems = $this->problems($group, $profile, $counterparty);
        if ($problems !== []) {
            throw new DomainException($group['supplier']->name.': '.implode('; ', $problems));
        }
        $contract = $form['contract'] ?? null;
        $org = strtolower((string) ($profile->header['Организация_Key'] ?? ''));
        if ($contract && (! $org || ! isset($this->orders->contracts($counterparty, $org)[$contract]))) {
            throw new DomainException('Договор не относится к выбранному поставщику и организации. Обновите выбор.');
        }
        $body = $this->body($order, $group, $profile, $counterparty, $contract, (bool) ($form['prices_with_vat'] ?? true));
        $record = OneCSupplierOrder::query()->updateOrCreate(['order_id' => $order->id, 'supplier_id' => $supplierId], [
            'profile_id' => $profile->id, 'status' => OneCSupplierOrder::QUEUED, 'counterparty_key' => $counterparty, 'total' => $body['СуммаДокумента'],
            'onec_order_guid' => null, 'onec_order_number' => null, 'onec_posted' => null, 'onec_deleted' => false, 'onec_doc_status' => null,
        ]);
        $record->forceFill(['onec_verified_goods' => null, 'onec_checked_at' => null])->save();
        $find = self::findPath($counterparty, $order->number, $body['Комментарий']);

        return $this->tasks->enqueue(SupplierOrderTaskHandler::TYPE, $record, 'Заказ поставщику: '.Str::limit($group['supplier']->name, 60)
            .' (заказ №'.$order->number.')', $user, ['body' => $body, 'find' => $find]);
    }

    public static function findPath(string $counterparty, string $orderNumber, string $fullComment): string
    {
        // 1C cannot compare its unlimited-length Comment field with eq. Exact LIKE patterns can.
        $pattern = fn (string $value): string => strtr($value, ["'" => "''", '[' => '[[]', '%' => '[%]', '_' => '[_]']);
        $comment = $pattern('Под заказ клиента kotlov.by №'.$orderNumber);
        $fullComment = $pattern($fullComment);

        return ODataReadTaskHandler::path(self::ENTITY, ['$filter' => "Контрагент_Key eq guid'".$counterparty
            ."' and DeletionMark eq false and (like(Комментарий,'".$comment."') or like(Комментарий,'".$fullComment."'))",
            '$select' => 'Ref_Key,Number', '$top' => '1']);
    }
}
