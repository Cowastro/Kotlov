<?php

namespace App\Services\Integrations\OneCBridge;

use App\Models\CommercialDocument;
use App\Models\IntegrationProduct;
use App\Models\OneCAgentTask;
use App\Models\OneCItem;
use App\Models\OneCOrderProfile;
use App\Models\OneCReference;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\CommercialDocuments\InvoiceCalculator;
use Brick\Math\BigDecimal;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Invoice accounting adapter for the verified UT customer-order endpoint, never a stock/posting action. */
final class OneCInvoiceExport
{
    public function mappings(CommercialDocument $document): array
    {
        $items = $document->items;
        $rows = IntegrationProduct::whereHas('source', fn ($q) => $q->where('code', 'onec'))
            ->where(fn ($q) => $q->whereNull('match_status')->orWhere('match_status', '!=', 'ignored'))
            ->where(fn ($q) => $q->whereIn('id', $items->pluck('onec_integration_product_id')->filter())
                ->orWhereIn('product_id', $items->pluck('product_id')->filter()))->get();
        $result = [];
        foreach ($items as $item) {
            $matches = $item->onec_integration_product_id ? $rows->where('id', $item->onec_integration_product_id)
                : ($item->product_id ? $rows->where('product_id', $item->product_id)->unique('external_id') : collect());
            if ($matches->count() === 1) {
                $result[$item->id] = $matches->first();
            }
        }

        return $result;
    }

    public function unresolved(CommercialDocument $document): Collection
    {
        $known = $this->mappings($document);

        return $document->items->reject(fn ($item) => isset($known[$item->id]));
    }

    public function suggestions(CommercialDocument $document): array
    {
        $choices = [];
        $missing = $this->unresolved($document);
        $normalize = static fn ($value) => preg_replace('/\s+/u', ' ', trim((string) $value));
        $names = $missing->map(fn ($item) => $normalize($item->name))->filter(fn ($name) => mb_strlen($name) >= 15);
        $byName = IntegrationProduct::whereHas('source', fn ($q) => $q->where('code', 'onec'))
            ->whereIn('name', $names)->get()->groupBy(fn ($row) => $normalize($row->name));
        foreach ($missing as $item) {
            $matches = $byName->get($normalize($item->name), collect());
            if (preg_match('/^(?:BEREG|TDK)-(\d{6,})$/iD', trim((string) $item->sku), $m)) {
                $rows = IntegrationProduct::whereHas('source', fn ($q) => $q->where('code', 'onec'))
                    ->where(fn ($q) => $q->where('name', 'like', '%'.$m[1].'%')->orWhereIn('external_sku', [$m[0], $m[1]]))
                    ->limit(21)->get();
                if ($rows->count() > 20) {
                    continue;
                }
                $codes = $rows->filter(fn ($row) => in_array($row->external_sku, [$m[0], $m[1]], true)
                    || preg_match('/(?<![\pL\d])'.$m[1].'(?![\pL\d])/u', $row->name));
                $matches = $matches->concat($codes)->unique('id');
            }
            if ($matches->count() === 1 && ! $matches->first()->product_id && $matches->first()->match_status !== 'ignored') {
                $card = OneCItem::fromExchangeKey($matches->first()->external_id);
                if ($card && ! $card->deletion_mark && ! $card->is_folder) {
                    $choices[$item->id] = $matches->first()->id;
                }
            }
        }

        return $choices;
    }

    /** Build the accounting rows without changing the invoice already delivered to the buyer. */
    public function accountingCopy(CommercialDocument $document): CommercialDocument
    {
        if ($document->type !== 'invoice' || $document->calculation_method || ! in_array($document->status, ['sent', 'accepted', 'paid'], true)) {
            return $document;
        }

        $copy = clone $document;
        $calculator = app(InvoiceCalculator::class);
        $lines = [];
        $items = $document->items->map(function ($original) use ($calculator, &$lines) {
            $item = clone $original;
            $price = $item->net_unit_price ?? $calculator->netPrice($item->unit_price, $item->vat_rate);
            $qty = $item->accounting_quantity ?? $item->quantity;
            $line = $calculator->line($qty, $price, $item->vat_rate, $item->discount_percent);
            $lines[] = $line;
            $item->forceFill(['accounting_quantity' => $qty, 'accounting_unit' => $item->accounting_unit ?: $item->unit,
                'net_unit_price' => $price, 'net_total' => $line['net_total'], 'vat_amount' => $line['vat_amount'], 'line_total' => $line['line_total']]);

            return $item;
        });
        $totals = $calculator->totals($lines);
        if ($totals['total'] !== (string) $document->total) {
            throw new DomainException("По строкам 1С {$totals['total']} BYN, в счёте {$document->total} BYN. Согласуйте расхождение до отправки.");
        }
        $copy->setRelation('items', $items);
        $copy->forceFill(['calculation_method' => InvoiceCalculator::METHOD, 'net_total' => $totals['net_total'], 'vat_total' => $totals['vat_total']]);

        return $copy;
    }

    public function delivery(CommercialDocument $document): string
    {
        $method = $document->contracts()->whereIn('status', ['signed', 'sent', 'generated'])->orderBy('id', 'desc')->first()?->terms_snapshot['delivery_method'] ?? null;

        return match ($method) {
            'pickup' => 'Самовывоз',
            'supplier' => 'ДоКлиента',
            default => $document->delivery_to_client ? 'ДоКлиента' : 'Самовывоз',
        };
    }

    public function preview(CommercialDocument $document, int $profileId, User $actor, ?string $contractKey = null, array $choices = [], ?string $delivery = null, ?string $address = null): array
    {
        $document->loadMissing('items', 'manager');
        $document = $this->accountingCopy($document);
        if ($document->type !== 'invoice' || $document->calculation_method !== InvoiceCalculator::METHOD
            || ! in_array($document->status, ['draft', 'sent', 'accepted', 'paid'], true)) {
            throw new DomainException('Сначала подготовьте расчёт счёта по строкам без НДС.');
        }
        if ($document->currency !== 'BYN' || (float) $document->discount_total !== 0.0 || (float) $document->delivery_price !== 0.0) {
            throw new DomainException('Выгрузка поддерживает BYN; доставку и скидку укажите в строках расчёта.');
        }
        if ($document->onec_invoice_guid) {
            throw new DomainException('Этот счёт уже выгружен в 1С: '.$document->onec_invoice_number);
        }
        $linkedOrders = $this->linkedOrders($document)->get();
        foreach ($linkedOrders as $linkedOrder) {
            if ($linkedOrder->onec_order_guid || OneCAgentTask::query()->whereMorphedTo('subject', $linkedOrder)->where('type', OrderTaskHandler::TYPE)->exists()) {
                throw new DomainException('Исходный заказ уже передан в 1С: '.($linkedOrder->onec_order_number ?: $linkedOrder->number).'. Второй документ не создаётся.');
            }
        }
        $profile = OneCOrderProfile::query()->where('document', OneCOrderProfile::INVOICE)->where('is_active', true)->find($profileId);
        if (! $profile || ! in_array('НомерПоДаннымКлиента', $profile->meta['keys'] ?? [], true)
            || ! in_array('ЦенаВключаетНДС', $profile->meta['keys'] ?? [], true)) {
            throw new DomainException('Выберите актуальную схему заказа клиента с ценой без НДС и номером для защиты от дублей.');
        }
        if (filled($document->client_unp) && $profile->customer_mode !== OneCOrderProfile::COMPANY) {
            throw new DomainException('Для организации выберите схему «Компания заказа — по УНП».');
        }
        if (blank($profile->meta['invoice_seller_unp'] ?? null) || ($profile->meta['invoice_seller_unp'] ?? null) !== ($document->seller_snapshot['unp'] ?? null)) {
            throw new DomainException('УНП продавца в схеме 1С не совпадает с продавцом счёта. Проверьте отдельную схему счетов.');
        }
        $currency = OneCReference::query()->where('kind', 'currency')->where('ref_key', $profile->header['Валюта_Key'] ?? '')
            ->where('deletion_mark', false)->first();
        if (! $currency || (! in_array(mb_strtoupper(trim($currency->description)), ['BYN', 'БЕЛОРУССКИЙ РУБЛЬ', 'БЕЛОРУССКИЕ РУБЛИ'], true) && $currency->code !== '933')) {
            throw new DomainException('В схеме не подтверждена валюта BYN. Обновите справочник валют.');
        }
        $calculator = app(InvoiceCalculator::class);
        $order = new Order(['number' => 'INVOICE-'.$document->id, 'company_unp' => $document->client_unp,
            'company_name' => $document->client_legal_name ?: $document->client_company,
            'customer_name' => $document->client_name, 'customer_phone' => $document->client_phone,
            'delivery_type' => 'pickup', 'delivery_price' => 0, 'discount' => 0, 'subtotal' => $document->subtotal,
            'total' => $document->total, 'payment_type' => 'invoice', 'payment_status' => 'unpaid']);
        $order->setRelation('manager', $document->manager);
        $order->setRelation('user', null);
        $items = collect();
        $details = [];
        $links = [];
        foreach ($document->items as $item) {
            $amounts = $calculator->line($item->accounting_quantity, $item->net_unit_price, $item->vat_rate, $item->discount_percent);
            foreach (['net_total', 'vat_amount', 'line_total'] as $field) {
                if ($amounts[$field] !== (string) $item->$field) {
                    throw new DomainException('Расчёт строки устарел: '.$item->name.'. Пересохраните расчёт.');
                }
            }
            $query = IntegrationProduct::query()->whereHas('source', fn ($q) => $q->where('code', 'onec'))
                ->where(fn ($q) => $q->whereNull('match_status')->orWhere('match_status', '!=', 'ignored'));
            $matches = $item->onec_integration_product_id ? $query->whereKey($item->onec_integration_product_id)->get()
                : ($item->product_id ? $query->where('product_id', $item->product_id)->get()->unique('external_id') : collect());
            $chosen = $choices[$item->id] ?? null;
            if (filled($chosen)) {
                if (! is_scalar($chosen) || ! ctype_digit((string) $chosen) || $matches->count() > 1 || ($item->onec_integration_product_id && ! $matches->count())) {
                    throw new DomainException('Проверьте связи товара в 1С: '.$item->name);
                }
                if ($matches->count() === 1 && (int) $matches->first()->id !== (int) $chosen) {
                    throw new DomainException('Связь с 1С изменилась. Откройте счёт заново.');
                }
                $matches = IntegrationProduct::whereHas('source', fn ($q) => $q->where('code', 'onec'))
                    ->where(fn ($q) => $q->whereNull('match_status')->orWhere('match_status', '!=', 'ignored'))
                    ->whereKey((int) $chosen)->get();
                $selection = $matches->first();
                if ($item->product_id && $selection && $selection->product_id && (int) $selection->product_id !== (int) $item->product_id) {
                    throw new DomainException('Номенклатура связана с другим товаром: '.$item->name);
                }
                if ($item->product_id && $selection && ! $selection->product_id) {
                    foreach ($links as $otherId => $selectedId) {
                        $sameProduct = $document->items->find($otherId)->product_id === $item->product_id;
                        if ($sameProduct !== ($selectedId === $selection->id)) {
                            throw new DomainException('Противоречивый выбор карточек 1С: '.$item->name);
                        }
                    }
                    $links[$item->id] = $selection->id;
                }
            }
            if ($matches->count() !== 1) {
                throw new DomainException('Выберите одну номенклатуру 1С для строки: '.$item->name);
            }
            $mapping = $matches->sole();
            $oneCItem = OneCItem::fromExchangeKey($mapping->external_id);
            $unit = $oneCItem ? OneCReference::query()->where('kind', 'unit')->where('ref_key', $oneCItem->unit_key)
                ->where('deletion_mark', false)->first() : null;
            if (! $oneCItem || $oneCItem->is_folder || $oneCItem->deletion_mark || ! $unit
                || $this->unit($unit->description) !== $this->unit((string) $item->accounting_unit)) {
                throw new DomainException('Учётная единица «'.$item->accounting_unit.'» не подтверждена в 1С для '.$item->name.'. Обновите справочник или исправьте единицу.');
            }
            $vat = OneCReference::query()->where('kind', 'vat_rate')->where('deletion_mark', false)->get()
                ->filter(function (OneCReference $ref) use ($item): bool {
                    if (preg_match('/^(\d+(?:[.,]\d+)?)\s*%$/u', trim($ref->description), $match)) {
                        return (float) str_replace(',', '.', $match[1]) === (float) $item->vat_rate;
                    }

                    return (float) $item->vat_rate === 0.0 && trim(mb_strtolower($ref->description)) === 'без ндс';
                });
            if ($vat->count() !== 1) {
                throw new DomainException('Не определена ставка НДС '.$item->vat_rate.'% в 1С. Обновите справочники.');
            }
            $virtualItem = new OrderItem(['product_id' => $item->product_id, 'product_name' => $item->name,
                'quantity' => $item->accounting_quantity, 'price' => 0, 'total' => $item->line_total]);
            $virtualItem->setRelation('integrationProduct', $mapping);
            $items->push($virtualItem);
            $details[] = [...$amounts, 'name' => $item->name, 'mapping' => $oneCItem->code.' · '.$oneCItem->description, 'unit' => $item->accounting_unit,
                'vat_key' => $vat->sole()->ref_key, 'unit_key' => $oneCItem->unit_key];
        }
        if ($details === [] || $calculator->totals($details)['total'] !== (string) $document->total
            || $calculator->totals($details)['net_total'] !== (string) $document->net_total
            || $calculator->totals($details)['vat_total'] !== (string) $document->vat_total) {
            throw new DomainException('Итоги счёта расходятся с расчётом строк.');
        }
        $order->setRelation('items', $items);
        $export = app(OneCOrderExport::class);
        $form = $export->defaults($order, $profile);
        $contracts = $this->contracts($document, $profileId);
        if ($contractKey !== null && $contractKey !== '') {
            if (! array_key_exists($contractKey, $contracts)) {
                throw new DomainException('Выбранный договор не относится к покупателю и организации счёта.');
            }
            $form['h']['Договор_Key'] = $contractKey;
        } elseif (count($contracts) > 1) {
            throw new DomainException('У покупателя несколько договоров. Выберите договор для этого счёта.');
        }
        $delivery ??= $this->delivery($document);
        if (! in_array($delivery, ['Самовывоз', 'ДоКлиента'], true)) {
            throw new DomainException('Уточните способ получения.');
        }
        $pickup = $delivery === 'Самовывоз';
        $address = $pickup ? '' : trim((string) $address);
        if (! $pickup && ($address === '' || mb_strlen($address) > 500)) {
            throw new DomainException('Укажите адрес доставки до клиента (до 500 символов) или выберите самовывоз.');
        }
        $form['address'] = $address;
        $form['delivery'] = $delivery;
        $form['status'] = 'КОбеспечению';
        $payment = trim((string) $document->payment_terms);
        $key = $form['h']['Договор_Key'] ?? null;
        $due = app(\App\Services\CommercialContracts\InvoicePaymentDeadline::class)
            ->resolve($document, $key ? ($contracts[$key] ?? '') : null);
        if ($due) {
            $method = str_contains($payment, 'по безналичному расчёту') ? ' по безналичному расчёту' : '';
            $payment = '100% предоплата'.$method.' до '.$due->format('d.m.Y').' включительно.';
        }
        $form['info'] = $pickup ? trim("Самовывоз\n".$payment) : trim($payment."\n".$document->delivery_terms);
        $form['comment'] = 'Счёт сайта '.$document->number.'; '.($document->client_legal_name ?: $document->client_company ?: $document->client_name);
        if (($pickup || $due) && $payment !== '') {
            $form['comment'] .= "\nОплата: ".$payment;
        }
        $form['author_key'] = app(OneCOrderAuthor::class)->key($actor);
        // Explicit manager replacement in this invoice profile only. Never change the actual author.
        $manager = $document->manager ?? $actor;
        $fallback = $profile->meta['invoice_manager_fallbacks'][$manager->getKey()] ?? null;
        $form['h']['Менеджер_Key'] = app(OneCOrderAuthor::class)->key($manager, $fallback);
        foreach (['Организация_Key', 'Партнер_Key', 'Контрагент_Key', 'Склад_Key', 'Соглашение_Key'] as $key) {
            if (blank($form['h'][$key] ?? null) || $form['h'][$key] === OneCReferences::ZERO) {
                throw new DomainException('В схеме не определено: '.OneCOrderProfiles::FIELDS[$key][0].'. Проверьте УНП и реквизиты.');
            }
        }
        $agreement = OneCReference::query()->where('kind', 'agreement')->where('ref_key', $form['h']['Соглашение_Key'])->where('deletion_mark', false)->first();
        if ($agreement) {
            foreach (['Организация_Key', 'Партнер_Key', 'Контрагент_Key'] as $field) {
                $owner = $agreement->data[$field] ?? null;
                if (filled($owner) && $owner !== OneCReferences::ZERO && strtolower($owner) !== strtolower((string) ($form['h'][$field] ?? ''))) {
                    throw new DomainException('Соглашение образца принадлежит другому покупателю или организации. Выберите подходящую схему счёта.');
                }
            }
            if (($agreement->data['ИспользуютсяДоговорыКонтрагентов'] ?? false) && blank($form['h']['Договор_Key'] ?? null)) {
                throw new DomainException('Для соглашения требуется договор покупателя. Обновите справочник договоров 1С.');
            }
        }
        $body = $export->body($order, $profile, $form, 0);
        $body['ЦенаВключаетНДС'] = false;
        $body['Статус'] = $form['status'];
        $body['СпособДоставки'] = $delivery;
        $body[OneCOrderProfiles::ADDRESS_FIELD] = $address;
        if (in_array('Согласован', $profile->meta['keys'] ?? [], true) || array_key_exists('Согласован', $body)) {
            $body['Согласован'] = true;
            if (in_array('ДатаСогласования', $profile->meta['keys'] ?? [], true)) {
                $body['ДатаСогласования'] = $body['Date'];
            }
        }
        if ($pickup && (array_key_exists('ДополнительнаяИнформацияПоДоставке', $body)
            || in_array('ДополнительнаяИнформацияПоДоставке', $profile->meta['keys'] ?? [], true))) {
            $body['ДополнительнаяИнформацияПоДоставке'] = $form['info'];
        }
        $body['Posted'] = false;
        if (in_array('ЭтоЗаказКакСчет', $profile->meta['keys'] ?? [], true)) {
            $body['ЭтоЗаказКакСчет'] = false;
        }
        foreach (['БанковскийСчетКонтрагента_Key', 'БанковскийСчетГрузополучателя_Key', 'Грузополучатель_Key',
            'ПеревозчикПартнер_Key', 'ОбъектРасчетов_Key', 'КонтактноеЛицо_Key', 'КартаЛояльности_Key', 'Сделка_Key', 'Назначение_Key'] as $key) {
            if (array_key_exists($key, $body)) {
                $body[$key] = OneCReferences::ZERO;
            }
        }
        foreach (['НазначениеПлатежа', 'ОсобыеУсловияПеревозкиОписание', 'НомерЭДЮридический', 'ЭтапГосконтрактаЕИС'] as $field) {
            if (array_key_exists($field, $body)) {
                $body[$field] = '';
            }
        }
        $body['НомерПоДаннымКлиента'] = self::clientNumber($document);
        $body['СуммаДокумента'] = (float) $document->total;
        foreach ($body['Товары'] as $i => &$row) {
            $line = $details[$i];
            $row['Цена'] = (float) $line['net_unit_price'];
            $row['Сумма'] = (float) $line['net_total'];
            $row['СуммаНДС'] = (float) $line['vat_amount'];
            $row['СуммаСНДС'] = (float) $line['line_total'];
            $row['СтавкаНДС_Key'] = $line['vat_key'];
            $row['ПроцентРучнойСкидки'] = (float) $line['discount_percent'];
            $undiscounted = $calculator->line($line['quantity'], $line['net_unit_price'], 0)['net_total'];
            $row['СуммаРучнойСкидки'] = BigDecimal::of($undiscounted)->minus($line['net_total'])->toFloat();
            // Base units belong to the item. A unit GUID is not a packaging reference.
            $row['Упаковка_Key'] = OneCReferences::ZERO;
            if (in_array('ЕдиницаИзмерения_Key', $profile->meta['row_keys'] ?? [], true)) {
                $row['ЕдиницаИзмерения_Key'] = $line['unit_key'];
            }
        }
        unset($row);
        if ($due && count($body['ЭтапыГрафикаОплаты'] ?? []) !== 1) {
            throw new DomainException('Для предоплаты по договору нужен один этап оплаты в профиле 1С.');
        }
        foreach ($body['ЭтапыГрафикаОплаты'] ?? [] as $i => $stage) {
            // Only override the single template stage for explicit full prepayment.
            if ($due || ($pickup && isset($stage['ВариантОплаты'])
                && preg_match('/^100\s*%\s*предоплата(?: по безналичному расчёту)?\.?$/iu', $payment))) {
                $body['ЭтапыГрафикаОплаты'][$i]['ВариантОплаты'] = 'ПредоплатаДоОтгрузки';
                $body['ЭтапыГрафикаОплаты'][$i]['ВариантОтсчета'] = 'ОтДатыЗаказа';
                $orderDay = \Carbon\CarbonImmutable::parse(substr($body['Date'], 0, 10), $due?->timezone);
                $body['ЭтапыГрафикаОплаты'][$i]['Сдвиг'] = $due ? (int) $orderDay->diffInDays($due, false) : 0;
                if ($due) {
                    $body['ЭтапыГрафикаОплаты'][$i]['ДатаПлатежа'] = $due->format('Y-m-d\T00:00:00');
                    $body['ЭтапыГрафикаОплаты'][$i]['ПроцентПлатежа'] = 100;
                }
            }
            $body['ЭтапыГрафикаОплаты'][$i]['СуммаПлатежа'] = (float) $document->total;
            $body['ЭтапыГрафикаОплаты'][$i]['СуммаНДС'] = (float) $document->vat_total;
        }

        return ['manager' => app(OneCReferences::class)->label('user', $body['Менеджер_Key'] ?? null),
            'body' => $body, 'links' => $links, 'lines' => $details, 'profile_id' => $profile->id,
            'buyer' => app(OneCReferences::class)->label('counterparty', $body['Контрагент_Key']) ?: $document->client_legal_name ?: $document->client_company ?: $document->client_name,
            'organization' => app(OneCReferences::class)->label('organization', $body['Организация_Key']),
            'contract' => app(OneCReferences::class)->label('contract', $body['Договор_Key'] ?? null),
            'net_total' => $document->net_total, 'vat_total' => $document->vat_total, 'total' => $document->total];
    }

    public function contracts(CommercialDocument $document, int $profileId): array
    {
        $profile = OneCOrderProfile::query()->where('document', OneCOrderProfile::INVOICE)->where('is_active', true)->find($profileId);
        $export = app(OneCOrderExport::class);
        $counterparty = filled($document->client_unp) ? $export->counterpartyByTaxId($document->client_unp) : null;

        return $profile && $counterparty ? $export->contracts($counterparty->ref_key, $profile->header['Организация_Key'] ?? null) : [];
    }

    public function enqueue(CommercialDocument $document, int $profileId, User $actor, ?string $contractKey = null, array $choices = [], ?string $delivery = null, ?string $address = null): OneCAgentTask
    {
        return DB::transaction(function () use ($document, $profileId, $actor, $contractKey, $choices, $delivery, $address): OneCAgentTask {
            $document = CommercialDocument::lockForUpdate()->findOrFail($document->id);
            $this->linkedOrders($document)->lockForUpdate()->get();
            // A failed/cancelled send may have reached 1C: retry the same frozen task, never prepare another body.
            if (OneCAgentTask::query()->whereMorphedTo('subject', $document)->where('type', OrderTaskHandler::TYPE)->exists()) {
                throw new DomainException('Выгрузка уже создана. Проверьте или повторите её в «Мост 1С»; второй счёт не отправляется.');
            }
            $preview = $this->preview($document, $profileId, $actor, $contractKey, $choices, $delivery, $address);
            foreach ($preview['links'] as $id => $rowId) {
                $line = $document->items->find($id);
                app(OneCOrderExport::class)->link(new OrderItem(['product_id' => $line->product_id, 'product_name' => $line->name]), $rowId);
            }
            $find = ODataReadTaskHandler::path('Document_ЗаказКлиента', ['$filter' => "НомерПоДаннымКлиента eq '".self::clientNumber($document)."'",
                '$select' => 'Ref_Key,Number', '$top' => '1']);

            return app(OneCAgentTasks::class)->enqueue(OrderTaskHandler::TYPE, $document, 'Счёт '.$document->number.' → 1С (заказ клиента)', $actor,
                // Ordinary writes reset Согласован on drafts. Use the existing order import mode only
                // for a supported, explicitly agreed draft. The agent still checks live supply.
                ['invoice' => true, 'load' => ($preview['body']['Согласован'] ?? null) === true
                    && $preview['body']['Posted'] === false && ($preview['body']['ЭтоЗаказКакСчет'] ?? null) === false
                    && $preview['body']['Статус'] === 'КОбеспечению',
                    'live_supply' => true, 'invoice_item_ids' => $document->items->pluck('id')->all(), 'body' => $preview['body'], 'find' => $find, 'profile_id' => $profileId,
                    'invoice_totals' => collect($preview)->only(['net_total', 'vat_total', 'total'])->all()]);
        });
    }

    public static function clientNumber(CommercialDocument $document): string
    {
        return 'kotlov-invoice-'.$document->id;
    }

    public function linkedOrders(CommercialDocument $document): Builder
    {
        return Order::query()->where(fn ($query) => $query
            ->whereIn('commercial_document_id', array_filter([$document->id, $document->source_document_id]))
            ->when($document->source_order_id, fn ($query) => $query->orWhereKey($document->source_order_id)));
    }

    private function unit(string $unit): string
    {
        return rtrim(mb_strtolower(trim($unit)), '.');
    }
}
