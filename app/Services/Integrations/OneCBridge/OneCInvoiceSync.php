<?php

namespace App\Services\Integrations\OneCBridge;

use App\Models\CommercialDocument;
use App\Models\OneCAgentTask;
use App\Models\OneCItem;
use App\Models\User;
use App\Services\CommercialDocuments\InvoiceCalculator;
use Illuminate\Support\Carbon;

/** Read back the saved document. Differences are visible; an issued invoice is never silently rewritten. */
final class OneCInvoiceSync
{
    public function enqueue(CommercialDocument $document, ?User $actor): ?OneCAgentTask
    {
        if (! $document->onec_invoice_guid || app(OneCAgentTasks::class)->activeFor($document, DocumentStatusTaskHandler::TYPE)) {
            return null;
        }

        return app(OneCAgentTasks::class)->enqueue(DocumentStatusTaskHandler::TYPE, $document,
            'Сверить счёт '.$document->number.' с 1С', $actor, ['queries' => ['invoices_1' => ODataReadTaskHandler::path('Document_ЗаказКлиента',
                ['$filter' => "Ref_Key eq guid'".$document->onec_invoice_guid."'"])] + self::stateQueries([$document->onec_invoice_guid]) + InvoiceAvailability::queries([$document->onec_invoice_guid])]);
    }

    public static function stateQueries(iterable $keys): array
    {
        $queries = [];
        foreach (collect($keys)->values()->chunk(5) as $i => $chunk) {
            $queries['invoice_states_'.($i + 1)] = ODataReadTaskHandler::path(OneCOrderStates::ENTITY, [
                '$filter' => $chunk->map(fn ($key) => "Заказ eq cast(guid'".$key."', 'Document_ЗаказКлиента')")->implode(' or '),
                '$select' => 'Заказ,Состояние,СуммаОплаты,ПроцентОплаты,ПроцентОтгрузки,СуммаДолга',
            ]);
        }

        return $queries;
    }

    public function apply(array $row, Carbon $observedAt, array $states = [], ?int $covered = null): bool
    {
        $document = CommercialDocument::where('onec_invoice_guid', strtolower((string) ($row['Ref_Key'] ?? '')))->first();
        if (! $document || (filled($document->onec_invoice_state['checked_at'] ?? null)
            && Carbon::parse($document->onec_invoice_state['checked_at'])->gt($observedAt))) {
            return false;
        }
        $task = OneCAgentTask::whereMorphedTo('subject', $document)->where('type', OrderTaskHandler::TYPE)->latest('id')->first();
        $expected = $document->onec_invoice_state['expected'] ?? $task?->payload['body'] ?? [];
        $actualLines = $row['Товары'] ?? null;
        $expectedLines = $expected['Товары'] ?? [];
        $differences = [];
        if (! is_array($actualLines)) {
            $differences[] = 'Не получены строки из 1С';
        } elseif (count($actualLines) !== count($expectedLines)) {
            $differences[] = 'Число строк · CRM '.count($expectedLines).' / 1С '.count($actualLines);
        }
        if (($row['ЦенаВключаетНДС'] ?? null) !== false) {
            $differences[] = 'Режим НДС · CRM без НДС / 1С '.(($row['ЦенаВключаетНДС'] ?? null) === true ? 'с НДС' : 'не указан');
        }
        if (! $this->same($row['СуммаДокумента'] ?? null, $document->total, 2)) {
            $differences[] = 'Итого · CRM '.$document->total.' / 1С '.($row['СуммаДокумента'] ?? '—');
        }
        foreach (['Организация_Key' => 'Организация', 'Контрагент_Key' => 'Контрагент', 'Партнер_Key' => 'Партнёр', 'Договор_Key' => 'Договор', 'Валюта_Key' => 'Валюта'] as $field => $label) {
            if (array_key_exists($field, $expected) && strtolower((string) ($row[$field] ?? '')) !== strtolower((string) $expected[$field])) {
                if ($field === 'Договор_Key') {
                    $refs = app(OneCReferences::class);
                    $label .= ' · CRM '.($refs->label('contract', $expected[$field]) ?? '—').' / 1С '.($refs->label('contract', $row[$field] ?? null) ?? '—');
                }
                $differences[] = $label;
            }
        }
        $units = null;
        foreach (is_array($actualLines) ? $actualLines : [] as $i => $line) {
            $prefix = 'Строка '.($i + 1).' · ';
            if (! is_array($line)) {
                $differences[] = $prefix.'нет данных';

                continue;
            }
            if (! isset($expectedLines[$i])) {
                continue;
            }
            $target = $expectedLines[$i];
            if ($line['Отменено'] ?? false) {
                $differences[] = $prefix.'отменена в 1С';
            }
            if (strtolower((string) ($line['Номенклатура_Key'] ?? '')) !== strtolower((string) ($target['Номенклатура_Key'] ?? ''))) {
                $differences[] = $prefix.'номенклатура';
            }
            foreach (['Количество' => 3, 'Цена' => 2, 'Сумма' => 2, 'СуммаНДС' => 2, 'СуммаСНДС' => 2] as $key => $scale) {
                if (! $this->same($line[$key] ?? null, $target[$key] ?? null, $scale)) {
                    $name = ['СуммаНДС' => 'НДС', 'СуммаСНДС' => 'Сумма с НДС'][$key] ?? $key;
                    $differences[] = $prefix.$name.' · CRM '.($target[$key] ?? '—').' / 1С '.($line[$key] ?? '—');
                }
            }
            if (array_key_exists('Упаковка_Key', $target)
                && strtolower((string) ($line['Упаковка_Key'] ?? '')) !== strtolower((string) $target['Упаковка_Key'])) {
                // Older invoice exports sent the base unit GUID as a package. Only accept its
                // correction to the empty package when the item and both quantities prove 1:1.
                $units ??= OneCItem::query()->where('is_folder', false)->where('deletion_mark', false)
                    ->whereIn('ref_key', collect($expectedLines)->pluck('Номенклатура_Key')->filter()->map(fn ($key) => strtolower($key))->unique())
                    ->pluck('unit_key', 'ref_key');
                $unit = $units->get(strtolower((string) ($line['Номенклатура_Key'] ?? '')));
                if (! $this->correctedBaseUnit($target, $line, $unit)) {
                    $differences[] = $prefix.'упаковка или единица измерения';
                }
            }
            foreach (['Характеристика_Key', 'СтавкаНДС_Key'] as $key) {
                if (array_key_exists($key, $target)) {
                    if (strtolower((string) ($line[$key] ?? '')) !== strtolower((string) $target[$key])) {
                        $differences[] = $prefix.($key === 'СтавкаНДС_Key' ? 'ставка НДС' : 'характеристика');
                    }
                }
            }
        }
        $register = collect($states)->filter(fn ($s) => strtolower($s['Заказ'] ?? '') === strtolower($document->onec_invoice_guid));
        $actions = collect(is_array($actualLines) ? $actualLines : [])->reject(fn ($line) => $line['Отменено'] ?? false)->pluck('ВариантОбеспечения');
        $state = ['supply' => ['covered' => $covered, 'total' => $actions->count(), 'ready' => $actions->filter(fn ($v) => $v === OneCOrderExport::SHIP)->count(), 'waiting' => $actions->filter(fn ($v) => in_array($v, [OneCOrderExport::PROVIDE, 'РезервироватьПоМереПоступления'], true))->count()],
            'delivery' => $row['СпособДоставки'] ?? null, 'order_state' => $register->count() === 1 ? $register->first() : null,
            'checked_at' => $observedAt->toIso8601String(), 'posted' => (bool) ($row['Posted'] ?? false),
            'agreed' => is_bool($row['Согласован'] ?? null) ? $row['Согласован'] : null,
            'deleted' => (bool) ($row['DeletionMark'] ?? false), 'status' => $row['Статус'] ?? null,
            'total' => $row['СуммаДокумента'] ?? null, 'matches' => $differences === [], 'differences' => $differences] + ($document->onec_invoice_state ?? []);
        $document->forceFill(['onec_invoice_state' => $state, 'onec_invoice_number' => ($row['Number'] ?? '') ?: $document->onec_invoice_number])->saveQuietly();

        return true;
    }

    private function correctedBaseUnit(array $target, array $line, ?string $unit): bool
    {
        if (! $unit || $unit === OneCReferences::ZERO || ($line['Упаковка_Key'] ?? null) !== OneCReferences::ZERO
            || strtolower((string) $target['Упаковка_Key']) !== strtolower($unit)) {
            return false;
        }
        foreach ([$target, $line] as $row) {
            if (! $this->same($row['КоличествоУпаковок'] ?? null, $row['Количество'] ?? null, 3)
                || (array_key_exists('ЕдиницаИзмерения_Key', $row) && strtolower((string) $row['ЕдиницаИзмерения_Key']) !== strtolower($unit))) {
                return false;
            }
        }

        return true;
    }

    private function same(mixed $actual, mixed $expected, int $scale): bool
    {
        if ($actual === null || $expected === null) {
            return false;
        }
        try {
            $calculator = app(InvoiceCalculator::class);

            return $calculator->decimal($actual, $scale) === $calculator->decimal($expected, $scale);
        } catch (\DomainException) {
            return false;
        }
    }
}
