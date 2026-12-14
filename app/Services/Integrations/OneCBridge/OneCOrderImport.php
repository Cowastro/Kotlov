<?php

namespace App\Services\Integrations\OneCBridge;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\IntegrationProduct;
use App\Models\IntegrationSource;
use App\Models\OneCItem;
use App\Models\OneCReference;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Services\Telephony\PhoneNumber;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Explicit, local transfer of an already posted 1C order. No agent tasks or carrier calls. */
final class OneCOrderImport
{
    public static function snapshot(array $doc): array
    {
        return [
            'version' => 1, 'currency_key' => strtolower((string) ($doc['Валюта_Key'] ?? '')),
            'comment' => mb_substr((string) ($doc['Комментарий'] ?? ''), 0, 4000),
            'address' => mb_substr((string) ($doc['АдресДоставки'] ?? ''), 0, 1000),
            'lines' => array_map(function (array $row) use ($doc): array {
                $gross = $row['СуммаСНДС'] ?? null;
                if ($gross === null && is_numeric($row['Сумма'] ?? null)) {
                    $gross = ($doc['ЦенаВключаетНДС'] ?? null) === true ? $row['Сумма']
                        : (is_numeric($row['СуммаНДС'] ?? null) ? (float) $row['Сумма'] + (float) $row['СуммаНДС'] : null);
                }

                return ['key' => strtolower((string) ($row['Номенклатура_Key'] ?? '')),
                    'unit_key' => strtolower((string) ($row['Упаковка_Key'] ?? $row['ЕдиницаИзмерения_Key'] ?? '')),
                    'quantity' => $row['Количество'] ?? null, 'gross' => $gross,
                    'cancelled' => (bool) ($row['Отменено'] ?? false),
                    'characteristic' => $row['Характеристика_Key'] ?? null];
            }, (array) ($doc['Товары'] ?? [])),
        ];
    }

    /** Narrow permission for this reviewed transfer, not general order creation. */
    public function allowed(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->is_active && $user->isManager() && OrderResource::canViewAny();
    }

    public function authorize(): User
    {
        abort_unless($this->allowed(), 403);

        return auth()->user();
    }

    public function existing(OneCReference $ref): ?Order
    {
        $order = Order::where('onec_order_guid', $ref->ref_key)->first();
        if ($order) {
            abort_unless(OrderResource::getEloquentQuery()->whereKey($order->id)->exists() && OrderResource::canView($order), 403);
        }

        return $order;
    }

    public function fingerprint(OneCReference $ref): string
    {
        $keys = array_column($ref->data['transfer']['lines'] ?? [], 'key');
        $links = OneCItem::whereIn('ref_key', $keys)->orderBy('ref_key')->get(['ref_key', 'description', 'article', 'product_id', 'unit_key', 'deletion_mark', 'is_folder'])->toArray();
        $integrations = IntegrationProduct::whereHas('source', fn ($q) => $q->where('code', 'onec'))->whereIn('external_id', $keys)->orderBy('id')->get(['id', 'external_id', 'product_id'])->toArray();
        $units = array_merge(array_column($ref->data['transfer']['lines'] ?? [], 'unit_key'), array_column($links, 'unit_key'));
        $refs = OneCReference::where(fn ($q) => $q->where('kind', 'currency')->where('ref_key', $ref->data['transfer']['currency_key'] ?? ''))
            ->orWhere(fn ($q) => $q->where('kind', 'unit')->whereIn('ref_key', $units))->orderBy('id')->get(['kind', 'ref_key', 'description', 'code', 'deletion_mark'])->toArray();

        return hash('sha256', json_encode([$ref->ref_key, $ref->data, $ref->code, $ref->deletion_mark, $ref->synced_at?->toIso8601String(), $links, $integrations, $refs]));
    }

    public function preview(OneCReference $ref): array
    {
        $this->authorize();
        if ($ref->kind !== 'order' || $ref->deletion_mark || ! $ref->synced_at || $ref->synced_at->isFuture() || $ref->synced_at->lt(now()->subHours(2))) {
            throw new DomainException('Нет свежего заказа 1С. Обновите заказы штатным чтением моста и повторите выбор.');
        }
        $d = $ref->data ?? [];
        if (($d['posted'] ?? false) !== true || ! in_array($d['status'] ?? '', ['КВыполнению', 'КОбеспечению'], true)) {
            throw new DomainException('Перенос доступен для проведённого открытого заказа 1С к выполнению или обеспечению.');
        }
        $clientNumber = trim((string) ($d['client_number'] ?? ''));
        if (str_starts_with(mb_strtolower($clientNumber), 'kotlov-')
            || ($clientNumber !== '' && Order::where('number', $clientNumber)->exists())
            || preg_match('/kotlov\.by\s*№\s*(?:ord|dby)-/iu', (string) ($d['text'] ?? ''))) {
            throw new DomainException('Уже есть исходный заказ сайта. Откройте его и используйте «Уже есть в 1С — связать».');
        }
        $s = $d['transfer'] ?? [];
        if (($s['version'] ?? null) !== 1 || empty($s['lines'])) {
            throw new DomainException('В старом срезе нет данных для переноса. Дождитесь штатного чтения заказов 1С после обновления.');
        }
        $currency = OneCReference::where('kind', 'currency')->where('ref_key', $s['currency_key'] ?? '')->where('deletion_mark', false)->first();
        if (! $currency || ! (in_array($currency->code, ['933', 'BYN'], true) || mb_strtoupper(trim($currency->description)) === 'BYN')) {
            throw new DomainException('Валюта заказа не подтверждена как BYN. Проверьте справочник валют моста; пересчёт валют не выполняется.');
        }
        $lines = [];
        foreach ($s['lines'] as $row) {
            $item = OneCItem::where('ref_key', $row['key'])->where('is_folder', false)->where('deletion_mark', false)->first();
            $bindings = IntegrationProduct::whereHas('source', fn ($q) => $q->where('code', 'onec'))->where('external_id', $row['key'])->whereNotNull('product_id')->where(fn ($q) => $q->whereNull('match_status')->orWhere('match_status', '!=', 'ignored'))->get();
            $ids = $bindings->pluck('product_id');
            if ($item?->product_id) {
                $ids->push($item->product_id);
            }
            $ids = $ids->unique();
            $product = $ids->count() === 1 ? Product::find($ids->first()) : null;
            if (! $item || ! $product || $bindings->count() !== 1) {
                throw new DomainException('Проверьте точную привязку товара 1С к каталогу: '.($item?->description ?: $row['key']).'. По названию товар не подбирается.');
            }
            $unit = OneCReference::where('kind', 'unit')->where('ref_key', ! empty($row['unit_key']) && $row['unit_key'] !== OneCReferences::ZERO ? $row['unit_key'] : $item->unit_key)->where('deletion_mark', false)->first();
            $qty = $row['quantity'];
            $sum = $row['gross'];
            $characteristic = $row['characteristic'] ?? '';
            if (! $unit || ! in_array(mb_strtolower(trim($unit->description, ' .')), ['шт', 'штука', 'штуки'], true)
                || ! is_numeric($qty) || $qty <= 0 || floor((float) $qty) != $qty || $qty > 100000
                || ! is_numeric($sum) || $sum < 0 || $row['cancelled']
                || ($characteristic !== '' && $characteristic !== OneCReferences::ZERO)) {
                throw new DomainException('Нужно проверить единицу, количество, характеристику или сумму с НДС: '.$item->description.'.');
            }
            $price = round((float) $sum / (int) $qty, 2);
            if (abs(round($price * (int) $qty, 2) - (float) $sum) > 0.001) {
                throw new DomainException('Сумму строки нельзя перенести без изменения округления: '.$item->description.'.');
            }
            $lines[] = ['product_id' => $product->id, 'integration_product_id' => $bindings->first()->id, 'price_tax_mode' => IntegrationSource::PRICE_TAX_INCLUSIVE, 'product_name' => $item->description, 'product_sku' => $item->article ?: $product->sku,
                'quantity' => (int) $qty, 'price' => $price, 'total' => round((float) $sum, 2)];
        }
        $total = round(array_sum(array_column($lines, 'total')), 2);
        if (! is_numeric($d['sum'] ?? null) || abs($total - (float) $d['sum']) > 0.001) {
            throw new DomainException('Итог 1С не совпадает с товарами. Проверьте доставку, скидки и услуги в исходном заказе.');
        }
        $comment = (string) ($s['comment'] ?? '');
        $phones = array_values(array_unique(array_filter(array_map(PhoneNumber::format(...), PhoneNumber::extract($comment)['phones']))));
        $firstLine = preg_split('/\R/u', $comment)[0] ?? '';
        $name = PhoneNumber::extract($firstLine)['note'];
        $name = preg_match('/^[\p{L}-]+\s+[\p{L}-]+\s+[\p{L}-]+$/uD', $name) ? $name : '';
        $address = trim((string) ($s['address'] ?? '')) ?: trim(implode("\n", array_slice(preg_split('/\R/u', $comment), 1)));

        return ['lines' => $lines, 'total' => $total, 'comment' => $comment, 'customer_name' => $name,
            'customer_phone' => count($phones) === 1 ? $phones[0] : '', 'phones' => $phones,
            'delivery_address' => $address, 'fingerprint' => $this->fingerprint($ref)];
    }

    public function create(string $key, array $input): Order
    {
        $user = $this->authorize();

        return DB::transaction(function () use ($key, $input, $user): Order {
            // Same reference lock is shared with the existing manual linking path.
            $ref = OneCReference::where('kind', 'order')->where('ref_key', strtolower($key))->lockForUpdate()->firstOrFail();
            if ($existing = $this->existing($ref)) {
                return $existing;
            }
            $preview = $this->preview($ref);
            $data = Validator::make($input, [
                'fingerprint' => ['required', 'string'], 'reviewed' => ['accepted'],
                'customer_name' => ['required', 'string', 'max:255'], 'customer_phone' => ['required', 'string', 'max:40'],
                'delivery_address' => ['nullable', 'string', 'max:1000'],
                'delivery_type' => ['required', 'in:evropochta,pickup'],
                'payment_type' => ['required', 'in:evropochta_cod,bank_transfer,cash,card'],
            ])->validate();
            if (! hash_equals($preview['fingerprint'], $data['fingerprint'])) {
                throw new DomainException('Заказ 1С обновился. Выберите его заново и проверьте данные.');
            }
            $phone = PhoneNumber::format($data['customer_phone']);
            if (! $phone) {
                throw new DomainException('Проверьте полный белорусский телефон клиента для статусов и СМС.');
            }
            if ($data['delivery_type'] === 'evropochta' && ! in_array($data['payment_type'], ['evropochta_cod', 'bank_transfer'], true)) {
                throw new DomainException('Для Европочты выберите наложенный платёж или безналичную предоплату.');
            }
            // Imported facts are not a new sale: suppress creation hooks that queue SMS or attach calls.
            $order = Order::withoutEvents(function () use ($data, $preview, $ref, $user, $phone): Order {
                $order = new Order;
                $order->forceFill([
                    'number' => Order::generateNumber(), 'status' => 'processing', 'manager_id' => $user->id,
                    'assigned_to' => '@'.($user->telegram_username ?: $user->name),
                    'customer_name' => trim($data['customer_name']), 'customer_phone' => $phone,
                    'delivery_type' => $data['delivery_type'], 'delivery_address' => $data['delivery_address'] ?? null,
                    'delivery_price' => 0, 'payment_type' => $data['payment_type'], 'payment_status' => 'pending',
                    'subtotal' => $preview['total'], 'total' => $preview['total'], 'discount' => 0,
                    'comment' => $preview['comment'], 'admin_comment' => 'Перенесён из 1С '.$ref->description.'. Оплата и параметры доставки требуют проверки.',
                    'onec_order_guid' => $ref->ref_key, 'onec_order_number' => $ref->description,
                    'onec_exported_at' => now(), 'onec_checked_at' => $ref->synced_at, 'onec_posted' => true,
                    'onec_deleted' => false, 'onec_doc_status' => $ref->data['status'],
                ])->save();

                return $order;
            });
            OrderItem::withoutEvents(function () use ($order, $preview): void {
                foreach ($preview['lines'] as $line) {
                    $order->items()->create($line + ['supply_captured_at' => now(), 'fulfillment_route' => 'clarifying',
                        'fulfillment_availability_status' => 'clarifying']);
                }
            });
            $order->managerComments()->create(['user_id' => $user->id, 'author_name' => $user->name,
                'body' => 'Перенесён заказ 1С '.$ref->description.' от '.$ref->code.'. Срез '.$ref->synced_at->toIso8601String().'. Клиент и телефон проверены менеджером. Отправление и уведомления не создавались.']);

            return $order;
        });
    }
}
