<?php

namespace App\Services\Integrations\OneCBridge;

use App\Models\CommercialDocument;
use App\Models\OneCAgentTask;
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
                ['$filter' => "Ref_Key eq guid'".$document->onec_invoice_guid."'"])] + self::stateQueries([$document->onec_invoice_guid])]);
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

    public function apply(array $row, Carbon $observedAt, array $states = []): bool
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
        $matches = is_array($actualLines) && count($actualLines) === count($expectedLines)
            && ($row['ЦенаВключаетНДС'] ?? null) === false
            && $this->same($row['СуммаДокумента'] ?? null, $document->total, 2);
        foreach (['Организация_Key', 'Контрагент_Key', 'Партнер_Key', 'Договор_Key', 'Валюта_Key'] as $field) {
            if (array_key_exists($field, $expected)) {
                $matches = $matches && strtolower((string) ($row[$field] ?? '')) === strtolower((string) $expected[$field]);
            }
        }
        foreach (is_array($actualLines) ? $actualLines : [] as $i => $line) {
            if (! is_array($line)) {
                $matches = false;

                continue;
            }
            $target = $expectedLines[$i] ?? [];
            $matches = $matches && ! ($line['Отменено'] ?? false)
                && strtolower((string) ($line['Номенклатура_Key'] ?? '')) === strtolower((string) ($target['Номенклатура_Key'] ?? ''));
            foreach (['Количество' => 3, 'Цена' => 2, 'Сумма' => 2, 'СуммаНДС' => 2, 'СуммаСНДС' => 2] as $key => $scale) {
                $matches = $matches && $this->same($line[$key] ?? null, $target[$key] ?? null, $scale);
            }
            foreach (['Упаковка_Key', 'Характеристика_Key', 'СтавкаНДС_Key'] as $key) {
                if (array_key_exists($key, $target)) {
                    $matches = $matches && strtolower((string) ($line[$key] ?? '')) === strtolower((string) $target[$key]);
                }
            }
        }
        $register = collect($states)->filter(fn ($s) => strtolower($s['Заказ'] ?? '') === strtolower($document->onec_invoice_guid));
        $actions = collect(is_array($actualLines) ? $actualLines : [])->reject(fn ($line) => $line['Отменено'] ?? false)->pluck('ВариантОбеспечения');
        $state = ['supply' => ['total' => $actions->count(), 'ready' => $actions->filter(fn ($v) => $v === OneCOrderExport::SHIP)->count(), 'waiting' => $actions->filter(fn ($v) => in_array($v, [OneCOrderExport::PROVIDE, 'РезервироватьПоМереПоступления'], true))->count()],
            'delivery' => $row['СпособДоставки'] ?? null, 'order_state' => $register->count() === 1 ? $register->first() : null,
            'checked_at' => $observedAt->toIso8601String(), 'posted' => (bool) ($row['Posted'] ?? false),
            'agreed' => is_bool($row['Согласован'] ?? null) ? $row['Согласован'] : null,
            'deleted' => (bool) ($row['DeletionMark'] ?? false), 'status' => $row['Статус'] ?? null,
            'total' => $row['СуммаДокумента'] ?? null, 'matches' => $matches] + ($document->onec_invoice_state ?? []);
        $document->forceFill(['onec_invoice_state' => $state, 'onec_invoice_number' => ($row['Number'] ?? '') ?: $document->onec_invoice_number])->saveQuietly();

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
