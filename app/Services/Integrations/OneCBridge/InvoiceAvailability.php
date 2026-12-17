<?php

namespace App\Services\Integrations\OneCBridge;

use App\Models\CommercialDocument;
use App\Models\OneCAgentTask;
use Illuminate\Support\Str;

/** Read-only estimate. No stock import, order routing or reservations. */
final class InvoiceAvailability
{
    public static function queries(iterable $guids): array
    {
        $selected = collect($guids)->flip();
        $drafts = CommercialDocument::whereNotNull('onec_invoice_guid')->where('type', 'invoice')
            ->get(['onec_invoice_guid', 'onec_invoice_state'])->reject(fn ($d) => ($d->onec_invoice_state['posted'] ?? false)
                || ($d->onec_invoice_state['deleted'] ?? false));
        $groups = [];
        foreach ($drafts as $draft) {
            if (! $selected->has($draft->onec_invoice_guid)) {
                continue;
            }
            $expected = $draft->onec_invoice_state['expected'] ?? [];
            foreach ($expected['Товары'] ?? [] as $line) {
                $warehouse = self::warehouse($line, $expected);
                $item = strtolower($line['Номенклатура_Key'] ?? '');
                if (Str::isUuid($warehouse) && $warehouse !== OneCReferences::ZERO && Str::isUuid($item)) {
                    $groups[$warehouse][$item] = true;
                }
            }
        }
        if (! $groups) {
            return [];
        }

        $queries = [];
        // For a single-invoice refresh, also read competing drafts without updating them.
        $peers = $drafts->reject(fn ($d) => $selected->has($d->onec_invoice_guid))
            ->filter(function ($d) use ($groups) {
                $expected = $d->onec_invoice_state['expected'] ?? [];

                return collect($expected['Товары'] ?? [])->contains(fn ($r) => isset($groups[self::warehouse($r, $expected)][strtolower($r['Номенклатура_Key'] ?? '')]));
            })->pluck('onec_invoice_guid')->unique()->values();
        foreach ($peers->chunk(8) as $i => $chunk) {
            $queries['availability_peers_'.$i] = ODataReadTaskHandler::path('Document_ЗаказКлиента', [
                '$filter' => $chunk->map(fn ($id) => "Ref_Key eq guid'$id'")->implode(' or '),
            ]);
        }
        $i = 0;
        foreach ($groups as $warehouse => $items) {
            foreach (array_chunk(array_keys($items), 8) as $chunk) {
                $filter = "Склад_Key eq guid'$warehouse' and (".collect($chunk)->map(fn ($id) => "Номенклатура_Key eq guid'$id'")->implode(' or ').')';
                foreach (['stock' => OneCStock::REGISTER, 'holds' => OneCStock::RESERVES] as $kind => $entity) {
                    $queries["availability_{$kind}_$i"] = ODataReadTaskHandler::path($entity, ['$filter' => $filter, '$top' => '5001']);
                }
                $i++;
            }
        }

        return $queries;
    }

    private static function warehouse(array $row, array $doc): string
    {
        $key = $row['Склад_Key'] ?? '';

        return strtolower($key && $key !== OneCReferences::ZERO ? $key : ($doc['Склад_Key'] ?? ''));
    }

    private static function dimension(array $row, array $doc = []): string
    {
        return self::warehouse($row, $doc).'|'.strtolower($row['Номенклатура_Key'] ?? '').'|'.strtolower($row['Характеристика_Key'] ?? OneCReferences::ZERO);
    }

    public static function read(OneCAgentTask $task): array
    {
        $queries = $task->payload['queries'] ?? [];
        if (! isset($queries['availability_stock_0'], $queries['availability_holds_0'])) {
            return [];
        }
        $docs = $stock = $holds = [];
        foreach ($queries as $name => $path) {
            if (! str_starts_with($name, 'availability_') && ! str_starts_with($name, 'invoices_')) {
                continue;
            }
            $part = ODataReadTaskHandler::part($task, $name);
            $json = $part['json'];
            if ($part['code'] !== 200 || ! is_array($json['value'] ?? null) || count($json['value']) > 5000
                || isset($json['odata.nextLink']) || isset($json['@odata.nextLink'])) {
                return [];
            }
            if (str_starts_with($name, 'availability_stock_')) {
                array_push($stock, ...$json['value']);
            } elseif (str_starts_with($name, 'availability_holds_')) {
                array_push($holds, ...$json['value']);
            } else {
                array_push($docs, ...$json['value']);
            }
        }

        return self::coverage($docs, $stock, $holds);
    }

    public static function coverage(array $docs, array $stock, array $holds): array
    {
        $onHand = $shipping = $held = $used = $result = [];
        foreach ([$stock, $holds] as $index => $rows) {
            foreach ($rows as $r) {
                if (($r['Назначение_Key'] ?? OneCReferences::ZERO) !== OneCReferences::ZERO) {
                    continue;
                }
                $key = self::dimension($r);
                $field = $index ? 'ВРезервеBalance' : 'ВНаличииBalance';
                if (! is_numeric($r[$field] ?? null) || ! is_numeric($r['КОтгрузкеBalance'] ?? null)) {
                    return [];
                }
                if ($index) {
                    $held[$key] = ($held[$key] ?? 0) + $r[$field] + $r['КОтгрузкеBalance'];
                } else {
                    $onHand[$key] = ($onHand[$key] ?? 0) + $r[$field];
                    $shipping[$key] = ($shipping[$key] ?? 0) + $r['КОтгрузкеBalance'];
                }
            }
        }

        // Oldest first, as a forecast only. A posted order is already reflected in the registers.
        foreach (collect($docs)->unique('Ref_Key')->sortBy([['Date', 'asc'], ['Number', 'asc'], ['Ref_Key', 'asc']]) as $doc) {
            if (($doc['Posted'] ?? true) || ($doc['DeletionMark'] ?? false) || ($doc['Статус'] ?? '') !== 'КОбеспечению'
                || ($doc['Согласован'] ?? null) === false) {
                continue;
            }
            $covered = 0;
            foreach ($doc['Товары'] ?? [] as $r) {
                if (($r['Отменено'] ?? false) || ($r['ВариантОбеспечения'] ?? '') !== OneCOrderExport::SHIP) {
                    continue;
                }
                if (($r['Обособленно'] ?? false) || ($r['Назначение_Key'] ?? OneCReferences::ZERO) !== OneCReferences::ZERO
                    || ($r['Серия_Key'] ?? OneCReferences::ZERO) !== OneCReferences::ZERO || ! is_numeric($r['Количество'] ?? null) || $r['Количество'] <= 0) {
                    continue 2;
                }
                $key = self::dimension($r, $doc);
                $free = ($onHand[$key] ?? 0) - max(0, $shipping[$key] ?? 0, $held[$key] ?? 0) - ($used[$key] ?? 0);
                if (round($free, 3) >= $r['Количество']) {
                    $covered++;
                }
                $used[$key] = ($used[$key] ?? 0) + $r['Количество'];
            }
            $result[strtolower($doc['Ref_Key'])] = $covered;
        }

        return $result;
    }
}
